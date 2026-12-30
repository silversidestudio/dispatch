<?php

namespace App\Services;

use App\Jobs\BuildCampaignPacingBatches;
use App\Jobs\BuildCampaignRecipientSnapshot;
use App\Jobs\PumpCampaigns;
use App\Models\AuditLog;
use App\Models\BiListImport;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\DeliveryEvent;
use App\Models\Organisation;
use App\Models\Segment;
use App\Models\SendingIdentity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CampaignService
{
    public function preflight(Campaign $c): array
    {
        $errors = [];
        $o = Organisation::findOrFail($c->organisation_id);
        $recipientLimit = app(CampaignRecipientLimit::class)->forCampaign($c);
        $identity = SendingIdentity::where('organisation_id', $o->id)->find($c->sending_identity_id);
        if ($identity?->archived_at && ! $c->snapshot) {
            $identity = null;
        }
        if ($o->status !== 'active') {
            $errors[] = 'This workspace is inactive. Ask your system administrator to restore access.';
        }if (! $o->postal_address) {
            $errors[] = 'Add the sender postal address in Workspace settings.';
        }
        if (! $identity) {
            $errors[] = 'Choose a sender address in Sending setup.';
        }
        if (! trim($c->subject) || ! trim(strip_tags($c->html)) || ! trim($c->text_body)) {
            $errors[] = 'Add a subject, email content and a plain-text version.';
        }
        if (! str_contains($c->html, '{{unsubscribe_url}}') || ! str_contains($c->text_body, '{{unsubscribe_url}}')) {
            $errors[] = 'Add an unsubscribe link to both the email and plain-text version.';
        }
        if (! str_contains($c->html, '{{sender_address}}')) {
            $errors[] = 'Add the company postal address to the email footer.';
        }
        if (($c->delivery_mode ?? 'sendgrid_live') === 'sendgrid_live' && ! in_array((int) $c->pacing_batch_size, Campaign::PACING_BATCH_SIZES, true)) {
            $errors[] = 'Choose a SendGrid batch size before preparing this campaign.';
        }
        if ($c->single_wave_only && ! in_array((int) $c->pacing_batch_size, Campaign::PACING_BATCH_SIZES, true)) {
            $errors[] = 'Choose a group size before limiting this campaign to one group.';
        }
        if (($c->delivery_mode ?? 'sendgrid_live') === 'sendgrid_live') {
            $warmup = app(SendGridWarmupGuard::class);
            if ($error = $warmup->configurationError($o)) {
                $errors[] = $error;
            } elseif (! in_array((int) $c->pacing_batch_size, $warmup->allowedBatchSizes($o), true)) {
                $errors[] = 'Choose a batch size within the current automatic SendGrid warm-up stage.';
            }
        }
        $errors = [...$errors, ...app(ProviderReadiness::class)->errors($c)];
        if (($c->snapshot['delivery_mode'] ?? $c->delivery_mode) === 'sendgrid_live' && (str_contains(strip_tags($c->snapshot['html'] ?? $c->html), 'Write your message here.') || str_contains(strip_tags($c->snapshot['html'] ?? $c->html), 'Your email headline'))) {
            $errors[] = 'The email still contains sample headline or message text. Replace it before sending.';
        }
        if ($c->bi_list_id) {
            if (! app(BiIntegrationAccess::class)->allows($o->id)) {
                $errors[] = 'The business data integration is not available for this workspace.';
            }
            $biImport = BiListImport::where('organisation_id', $o->id)->where('campaign_id', $c->id)->where('bi_list_id', $c->bi_list_id)->first();
            if (! $biImport || $biImport->status !== 'completed' || $biImport->eligibility_status !== 'complete') {
                $errors[] = 'The business list import and eligibility checks must finish before this campaign can be reviewed.';
            }
            $all = $c->recipients()->count();
            $eligible = $c->recipients()->whereIn('status', ['pending', 'deferred'])->whereIn('bi_approval_status', ['approved', 'expired'])
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('suppressions')->whereColumn('suppressions.organisation_id', 'campaign_recipients.organisation_id')->whereColumn('suppressions.email', 'campaign_recipients.email'))->count();
        } else {
            $snapshotReady = $c->recipient_snapshot_status === 'complete' && $c->snapshot !== null;
            $all = $snapshotReady ? (int) $c->audience_count : null;
            $eligible = $snapshotReady ? max((int) $c->recipient_snapshot_eligible, (int) ($c->snapshot['eligible_recipient_count'] ?? 0)) : null;
        }
        $pilot = app(SendGridPilotGuard::class);
        if ($eligible === 0) {
            $errors[] = 'No contacts in this audience are currently eligible. Review contact eligibility or choose another audience.';
        }if ($eligible !== null && $eligible > $recipientLimit) {
            $errors[] = 'This audience is over this workspace’s '.number_format($recipientLimit).'-recipient campaign limit. Adjust the workspace limit or choose a smaller audience.';
        }

        return ['pilot' => ['enabled' => $pilot->enabled(), 'recipient_allowlist_enabled' => $pilot->recipientAllowlistEnabled(), 'daily_limit' => (int) config('dispatch.pilot.daily_limit')], 'errors' => $errors, 'total' => $all, 'eligible' => $eligible, 'excluded' => $all === null || $eligible === null ? null : $all - $eligible, 'provider' => $c->delivery_mode ?? 'simulation', 'sender_name' => $c->snapshot['sender_name'] ?? $identity?->name ?? 'Missing', 'sender_email' => $c->snapshot['sender_email'] ?? $identity?->email ?? 'preview@example.test', 'sender' => ($c->snapshot['sender_name'] ?? $identity?->name ?? 'Missing').' <'.($c->snapshot['sender_email'] ?? $identity?->email ?? 'missing').'>', 'tracking' => ['open' => (bool) ($c->snapshot['open_tracking'] ?? $c->open_tracking), 'click' => (bool) ($c->snapshot['click_tracking'] ?? $c->click_tracking)], 'postal_address' => $c->snapshot['sender_address'] ?? $o->postal_address];
    }

    public function snapshotErrors(Campaign $campaign): array
    {
        if (($campaign->snapshot['delivery_mode'] ?? $campaign->delivery_mode) === 'sendgrid_live' && ! in_array((int) ($campaign->snapshot['pacing']['batch_size'] ?? $campaign->pacing_batch_size), Campaign::PACING_BATCH_SIZES, true)) {
            return ['Choose a SendGrid batch size before sending this campaign.'];
        }
        if (($campaign->snapshot['delivery_mode'] ?? $campaign->delivery_mode) === 'sendgrid_live') {
            $organisation = Organisation::find($campaign->organisation_id);
            if (! $organisation) {
                return ['The company’s SendGrid warm-up settings are unavailable.'];
            }
            if ($error = app(SendGridWarmupGuard::class)->campaignBatchError($campaign, $organisation)) {
                return [$error];
            }
        }

        if ($campaign->bi_list_id) {
            return [];
        }

        $errors = [];
        $eligible = (int) $campaign->recipient_snapshot_eligible;
        $recipientLimit = app(CampaignRecipientLimit::class)->forCampaign($campaign);
        if ($eligible === 0) {
            $errors[] = 'No eligible contacts were found for this campaign.';
        }
        if ($eligible > $recipientLimit) {
            $errors[] = 'This audience is over this workspace’s '.number_format($recipientLimit).'-recipient campaign limit.';
        }

        $pilot = app(SendGridPilotGuard::class);
        if (($campaign->snapshot['delivery_mode'] ?? $campaign->delivery_mode) === 'sendgrid_live' && $pilot->enabled()) {
            if ($pilot->recipientAllowlistEnabled()) {
                $allowlist = array_map('strtolower', config('dispatch.pilot.recipients', []));
                if ($allowlist === [] || $campaign->recipients()->whereNotIn('email', $allowlist)->exists()) {
                    $errors[] = 'This audience includes addresses outside the approved test list.';
                }
            }
            if ($eligible > $pilot->remaining()) {
                $errors[] = 'This audience is larger than the remaining test allowance for today.';
            }
        }

        return $errors;
    }

    public function ready(Campaign $campaign): void
    {
        DB::transaction(function () use ($campaign) {
            $c = Campaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            $this->requireState($c, ['draft']);
            if ($c->archived_at || $c->trashed()) {
                throw ValidationException::withMessages(['campaign' => 'Restore this campaign before preparing it for sending.']);
            }
            $p = $this->preflight($c);
            if ($p['errors']) {
                throw ValidationException::withMessages(['campaign' => implode(' ', $p['errors'])]);
            }$c->update(['status' => 'ready']);
            AuditLog::record('campaign.ready', $c->organisation_id, ['campaign_id' => $c->id]);
        });
    }

    public function schedule(Campaign $campaign, \DateTimeInterface $when, bool $confirmed = false): void
    {
        DB::transaction(function () use ($campaign, $when, $confirmed) {
            $c = Campaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            $this->requireState($c, ['draft', 'ready']);
            if ($c->archived_at || $c->trashed()) {
                throw ValidationException::withMessages(['campaign' => 'Restore this campaign before scheduling it.']);
            }
            $organisation = Organisation::whereKey($c->organisation_id)->lockForUpdate()->firstOrFail();
            if ($c->campaign_series_id) {
                $activeWave = Campaign::where('organisation_id', $c->organisation_id)
                    ->where('campaign_series_id', $c->campaign_series_id)
                    ->whereKeyNot($c->id)
                    ->whereIn('status', ['scheduled', 'processing', 'paused'])
                    ->exists();
                if ($activeWave) {
                    throw ValidationException::withMessages(['campaign' => 'Another wave in this series is still active. Finish or cancel it before scheduling this one.']);
                }

                $isSimulation = ($c->delivery_mode ?? 'sendgrid_live') === 'simulation';
                $previousModes = $isSimulation ? ['simulation'] : ['sendgrid_live', 'smtp_live'];
                $lastWaveSubmission = DB::table('delivery_attempts as previous_attempt')
                    ->join('campaign_recipients as previous_recipient', 'previous_recipient.id', '=', 'previous_attempt.campaign_recipient_id')
                    ->join('campaigns as previous_campaign', 'previous_campaign.id', '=', 'previous_recipient.campaign_id')
                    ->where('previous_campaign.organisation_id', $c->organisation_id)
                    ->where('previous_campaign.campaign_series_id', $c->campaign_series_id)
                    ->where('previous_campaign.id', '!=', $c->id)
                    ->whereIn('previous_campaign.delivery_mode', $previousModes)
                    ->whereIn('previous_attempt.outcome', ['accepted', 'submitting', 'uncertain'])
                    ->whereNotNull('previous_attempt.finished_at')
                    ->max('previous_attempt.finished_at');
                if ($lastWaveSubmission) {
                    $earliestNextWave = \Illuminate\Support\Carbon::parse($lastWaveSubmission);
                    if ($isSimulation) {
                        $interval = (int) ($organisation->simulation_pacing_interval_minutes ?? 0);
                        if ($interval > 0) {
                            $earliestNextWave->addMinutes(min(1440, $interval));
                        }
                    } else {
                        $interval = (int) ($organisation->campaign_pacing_interval_hours ?? config('dispatch.campaign_queue.pacing_interval_hours', 7));
                        $earliestNextWave->addHours(max(1, min(168, $interval)));
                    }
                    if ($when < $earliestNextWave) {
                        throw ValidationException::withMessages(['scheduled_at' => 'The next group can be scheduled from '.$earliestNextWave->format('j M Y, H:i').' after the previous group’s configured interval.']);
                    }
                }
            }
            if (in_array($c->delivery_mode, ['sendgrid_live', 'smtp_live'], true)) {
                if (! $confirmed) {
                    throw ValidationException::withMessages(['campaign' => 'Type SEND in the confirmation field to schedule this live campaign.']);
                }$c->live_authorised_at = now();
            }
            $p = $this->preflight($c);
            if ($p['errors']) {
                throw ValidationException::withMessages(['campaign' => implode(' ', $p['errors'])]);
            }$identity = SendingIdentity::where('organisation_id', $c->organisation_id)->findOrFail($c->sending_identity_id);
            $o = Organisation::findOrFail($c->organisation_id);
            $provider = match ($c->delivery_mode) {
                'simulation' => 'simulation',
                'smtp_live' => 'smtp',
                default => 'sendgrid',
            };
            $c->campaign_series_id ??= (string) \Illuminate\Support\Str::uuid();
            $deliveryMode = $c->delivery_mode ?? 'simulation';
            $pacing = ['batch_size' => $c->pacing_batch_size, 'auto_growth' => (bool) $c->pacing_auto_growth];
            if ($deliveryMode === 'simulation') {
                $pacing['interval_minutes'] = (int) ($o->simulation_pacing_interval_minutes ?? 0);
            } elseif (in_array($deliveryMode, ['sendgrid_live', 'smtp_live'], true)) {
                $pacing['interval_hours'] = max(1, min(168, (int) ($o->campaign_pacing_interval_hours ?? config('dispatch.campaign_queue.pacing_interval_hours', 7))));
            }
            $c->snapshot = ['subject' => $c->subject, 'preview_text' => $c->preview_text, 'html' => app(EmailContentService::class)->clean($c->html), 'text_body' => $c->text_body, 'sender_name' => $identity->name, 'sender_email' => $identity->email, 'reply_to' => $c->reply_to ?: $identity->reply_to, 'sender_address' => $o->postal_address, 'provider' => $provider, 'delivery_mode' => $deliveryMode, 'open_tracking' => (bool) $c->open_tracking, 'click_tracking' => (bool) $c->click_tracking, 'recipient_limit' => app(CampaignRecipientLimit::class)->forOrganisation($o), 'pacing' => $pacing, 'single_wave_only' => (bool) $c->single_wave_only, 'campaign_series_id' => $c->campaign_series_id, 'series_excluded_at_snapshot' => 0, 'unsubscribe_base' => rtrim(config('app.url'), '/'), 'notification_user_ids' => array_values(array_unique(array_filter([$c->created_by, auth()->id()])))];
            $snapshot = $c->snapshot;
            if ($snapshot['provider'] === 'sendgrid') {
                $snapshot['sendgrid_credential'] = $o->sendGridCredentialFingerprint();
            } elseif ($snapshot['provider'] === 'smtp') {
                $snapshot['smtp_credential'] = app(SmtpDeliveryAccess::class)->fingerprint();
            }
            $snapshot['suppressed_at_snapshot'] = 0;
            $snapshot['other_ineligible_at_snapshot'] = 0;
            $snapshot['eligible_recipient_count'] = null;
            $snapshot['audience'] = $c->bi_list_id
                ? ['type' => 'bi_list', 'id' => $c->bi_list_id, 'rules' => null]
                : ['type' => $c->audience_type, 'id' => $c->audience_id, 'rules' => $c->audience_type === 'segment' ? Segment::findOrFail($c->audience_id)->rules : null];
            $c->snapshot = $snapshot;
            $c->status = 'scheduled';
            $c->scheduled_at = $when;
            $c->audience_count = 0;
            $c->excluded_count = 0;
            $c->recipient_snapshot_status = $c->bi_list_id ? 'complete' : 'building';
            $c->recipient_snapshot_cursor = null;
            $c->recipient_snapshot_processed = 0;
            $c->recipient_snapshot_eligible = $c->bi_list_id ? $c->recipients()->count() : 0;
            $c->recipient_snapshot_error = null;
            $c->recipient_snapshot_max_contact_id = $c->bi_list_id
                ? null
                : (int) Contact::where('organisation_id', $c->organisation_id)->max('id');
            $c->recipient_snapshot_started_at = $c->bi_list_id ? null : now();
            $c->recipient_snapshot_finished_at = $c->bi_list_id ? now() : null;
            $c->pacing_current_batch = 1;
            $c->pacing_batch_end = null;
            $c->pacing_next_batch_at = null;
            $c->pacing_assignment_cursor = 0;
            $c->pacing_assignment_processed = 0;
            $c->pacing_assignment_status = $c->bi_list_id && $c->pacing_batch_size ? 'building' : 'complete';
            if ($c->bi_list_id) {
                $c->audience_count = $c->recipient_snapshot_eligible;
                $snapshot['eligible_recipient_count'] = $c->recipient_snapshot_eligible;
                $c->snapshot = $snapshot;
            }
            $c->save();
            AuditLog::record('campaign.scheduled', $c->organisation_id, ['campaign_id' => $c->id]);
            if (! $c->bi_list_id) {
                BuildCampaignRecipientSnapshot::dispatch($c->id)->afterCommit();
            } elseif ($c->pacing_batch_size) {
                BuildCampaignPacingBatches::dispatch($c->id)->afterCommit();
            }
            PumpCampaigns::dispatch()->delay($when)->afterCommit();
        });
    }

    public function cancel(Campaign $campaign): void
    {
        DB::transaction(function () use ($campaign) {
            $c = Campaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            $this->requireState($c, ['draft', 'ready', 'scheduled', 'processing', 'paused']);
            $c->update(['status' => 'cancelled']);
            if ($c->recipient_snapshot_status === 'building') {
                $c->update(['recipient_snapshot_status' => 'cancelled', 'recipient_snapshot_finished_at' => now()]);
            }
            $c->recipients()->whereIn('status', ['pending', 'deferred'])->update(['status' => 'cancelled', 'queue_reserved_at' => null]);
            AuditLog::record('campaign.cancelled', $c->organisation_id, ['campaign_id' => $c->id]);
        });
    }

    public function pause(Campaign $campaign): void
    {
        DB::transaction(function () use ($campaign) {
            $c = Campaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            $this->requireState($c, ['scheduled', 'processing']);
            $c->update(['paused_from' => $c->status, 'status' => 'paused']);
            $c->recipients()->whereIn('status', ['pending', 'deferred'])->update(['queue_reserved_at' => null]);
            AuditLog::record('campaign.paused', $c->organisation_id, ['campaign_id' => $c->id]);
        });
    }

    public function resume(Campaign $campaign): void
    {
        DB::transaction(function () use ($campaign) {
            $c = Campaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            $this->requireState($c, ['paused']);
            $c->update(['status' => $c->paused_from ?? 'processing', 'paused_from' => null]);
            AuditLog::record('campaign.resumed', $c->organisation_id, ['campaign_id' => $c->id]);
            if (! Organisation::whereKey($c->organisation_id)->value('sendgrid_health_hold_at')) {
                DB::afterCommit(fn () => app(InAppNotificationService::class)->campaignResumed($c));
            }
            if ($c->recipient_snapshot_status === 'building') {
                BuildCampaignRecipientSnapshot::dispatch($c->id)->afterCommit();
            } else {
                PumpCampaigns::dispatch()->afterCommit();
            }
        });
    }

    public function requireState(Campaign $c, array $states): void
    {
        if (! in_array($c->status, $states, true)) {
            throw ValidationException::withMessages(['campaign' => 'This campaign can’t move to that status. Refresh the page to see its current status.']);
        }
    }

    public function event(CampaignRecipient $r, string $type, string $key, array $metadata = []): void
    {
        $campaign = Campaign::findOrFail($r->campaign_id);
        $mode = $campaign->snapshot['delivery_mode'] ?? 'simulation';
        $provider = $campaign->snapshot['provider'] ?? ($mode === 'smtp_live' ? 'smtp' : (str_starts_with($mode, 'sendgrid_') ? 'sendgrid' : 'simulation'));
        DeliveryEvent::firstOrCreate(['event_key' => $key], ['organisation_id' => $r->organisation_id, 'campaign_id' => $r->campaign_id, 'campaign_recipient_id' => $r->id, 'type' => $type, 'simulated' => ! in_array($mode, ['sendgrid_live', 'smtp_live'], true), 'provider' => $provider, 'occurred_at' => now(), 'metadata' => $metadata]);
    }

    public function complete(int $id): void
    {
        $completed = DB::transaction(function () use ($id) {
            $c = Campaign::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($c->status === 'processing' && $c->recipient_snapshot_status === 'complete' && ! $c->recipients()->whereIn('status', ['pending', 'deferred', 'submitting', 'uncertain'])->exists()) {
                $c->update(['status' => 'completed', 'completed_at' => now()]);
                AuditLog::record('campaign.completed', $c->organisation_id, ['campaign_id' => $c->id]);

                return $c->fresh();
            }

            return null;
        });

        if ($completed) {
            app(InAppNotificationService::class)->campaignFinished($completed);
        }
    }
}
