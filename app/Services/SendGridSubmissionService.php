<?php

namespace App\Services;

use App\Delivery\DeliveryMessage;
use App\Delivery\SendGridDeliveryProvider;
use App\Delivery\SmtpDeliveryProvider;
use App\Delivery\SubmissionResult;
use App\Exceptions\PilotSubmissionBlocked;
use App\Exceptions\WarmupSubmissionBlocked;
use App\Jobs\DeliverRecipient;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\DeliveryAttempt;
use App\Models\DeliveryEvent;
use App\Models\Organisation;
use App\Models\Suppression;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class SendGridSubmissionService
{
    public function handle(int $id): void
    {
        $initial = CampaignRecipient::findOrFail($id);
        $initialCampaign = Campaign::findOrFail($initial->campaign_id);
        $bi = $initialCampaign->bi_list_id !== null;
        if ($bi) {
            if (! app(BiIntegrationAccess::class)->allows($initial->organisation_id)) {
                $initial->update(['status' => 'deferred', 'next_attempt_at' => now()->addMinutes(5), 'bi_approval_status' => 'integration_disabled', 'queue_reserved_at' => null]);

                return;
            }
            if (! app(BiEligibilityService::class)->hasCurrentApproval($initial)) {
                try {
                    app(BiEligibilityService::class)->refreshRecipient($initial);
                } catch (\Throwable) {
                    CampaignRecipient::whereKey($id)->whereIn('status', ['pending', 'deferred'])->update(['status' => 'deferred', 'next_attempt_at' => now()->addMinutes(2), 'bi_approval_status' => 'retry', 'queue_reserved_at' => null]);

                    return;
                }
                $initial->refresh();
                if (! app(BiEligibilityService::class)->hasCurrentApproval($initial)) {
                    if ($initial->bi_approval_status === 'missing' || $initial->bi_approval_status === 'retry') {
                        $initial->update(['status' => 'deferred', 'next_attempt_at' => now()->addMinutes(2), 'queue_reserved_at' => null]);
                    }

                    return;
                }
            }
        }
        $attempt = DB::transaction(function () use ($initial) {
            $c = Campaign::whereKey($initial->campaign_id)->lockForUpdate()->firstOrFail();
            $r = CampaignRecipient::whereKey($initial->id)->lockForUpdate()->firstOrFail();
            if ($r->organisation_id !== $c->organisation_id || $c->status !== 'processing' || ! in_array($r->status, ['pending', 'deferred']) || ($r->next_attempt_at && $r->next_attempt_at->isFuture())) {
                if (in_array($r->status, ['pending', 'deferred'])) {
                    $r->update(['queue_reserved_at' => null]);
                }

                return null;
            }
            if (Organisation::whereKey($c->organisation_id)->value('status') !== 'active') {
                $r->update(['queue_reserved_at' => null]);

                return null;
            }
            $isBiRecipient = $r->bi_contact_id !== null;
            $contact = $r->contact_id ? Contact::where('organisation_id', $c->organisation_id)->lockForUpdate()->find($r->contact_id) : null;
            $eligible = $isBiRecipient
                ? app(BiIntegrationAccess::class)->allows($r->organisation_id) && app(BiEligibilityService::class)->hasCurrentApproval($r)
                : $contact && $contact->email === $r->email && app(EligibilityService::class)->eligibleForAudience($contact, $c->audience_type, $c->audience_id, $c->snapshot['audience']['rules'] ?? null);
            if ($isBiRecipient && (! app(BiIntegrationAccess::class)->allows($r->organisation_id) || ! app(BiEligibilityService::class)->hasCurrentApproval($r))) {
                $r->update(['status' => 'deferred', 'next_attempt_at' => now()->addMinute(), 'queue_reserved_at' => null]);

                return null;
            }
            if (! $eligible) {
                $r->update(['status' => 'suppressed', 'delivery_status' => 'suppressed', 'queue_reserved_at' => null]);
                app(CampaignService::class)->event($r, 'suppressed', 'suppressed-'.$r->id);

                return null;
            }
            $pilot = app(SendGridPilotGuard::class);
            $mode = $c->snapshot['delivery_mode'] ?? '';
            $provider = $mode === 'smtp_live' ? 'smtp' : 'sendgrid';
            if ($mode === 'sendgrid_live') {
                $warmup = app(SendGridWarmupGuard::class);
                if ($reason = $warmup->campaignBatchError($c)) {
                    $r->update(['queue_reserved_at' => null]);
                    $c->update(['status' => 'paused', 'paused_from' => 'processing']);
                    AuditLog::record('campaign.warmup_blocked', $c->organisation_id, ['campaign_id' => $c->id, 'reason' => $reason]);

                    return null;
                }
                if ($warmup->blockReason(Organisation::findOrFail($c->organisation_id)) === 'warmup_daily_limit_reached') {
                    $r->update(['status' => 'deferred', 'next_attempt_at' => now('UTC')->startOfDay()->addDay(), 'queue_reserved_at' => null]);

                    return null;
                }
            }
            $block = in_array($mode, ['sendgrid_live', 'smtp_live'], true) ? $pilot->blockReason($r->email, $c->organisation_id) : null;
            if ($block) {
                $c->update(['status' => 'paused', 'paused_from' => 'processing']);
                AuditLog::record('campaign.pilot_blocked', $c->organisation_id, ['campaign_id' => $c->id, 'diagnostic' => $block]);

                return null;
            }
            if (app(ProviderReadiness::class)->errors($c, true)) {
                $r->update(['status' => 'deferred', 'next_attempt_at' => now()->addMinute(), 'queue_reserved_at' => null]);

                return null;
            }
            $rateKey = $provider === 'smtp'
                ? 'smtp-submissions:platform'
                : 'sendgrid-submissions:'.$c->organisation_id;
            $perMinute = (int) config('dispatch.'.$provider.'.per_minute', 30);
            $allowed = Cache::lock($rateKey.':reservation', 5)->block(2, function () use ($rateKey, $perMinute) {
                if (RateLimiter::tooManyAttempts($rateKey, $perMinute)) {
                    return false;
                }RateLimiter::hit($rateKey, 60);

                return true;
            });
            if (! $allowed) {
                $r->update(['status' => 'deferred', 'next_attempt_at' => now()->addSeconds(max(5, RateLimiter::availableIn($rateKey))), 'queue_reserved_at' => null]);

                return null;
            }
            $number = $r->attempt_count + 1;
            $a = DeliveryAttempt::create(['organisation_id' => $r->organisation_id, 'campaign_recipient_id' => $r->id, 'number' => $number, 'provider' => $provider, 'correlation_id' => (string) Str::uuid(), 'outcome' => 'submitting', 'provider_message_id' => '', 'started_at' => now()]);
            $r->update(['status' => 'submitting', 'attempt_count' => $number, 'next_attempt_at' => null, 'queue_reserved_at' => null]);

            return $a;
        });
        if (! $attempt) {
            app(CampaignService::class)->complete($initial->campaign_id);

            return;
        }
        // No external request is made inside a database transaction. A reserved attempt is never replayed.
        $r = $initial->fresh();
        $c = Campaign::findOrFail($r->campaign_id);
        $contact = $r->contact_id ? Contact::where('organisation_id', $r->organisation_id)->find($r->contact_id) : null;
        $eligible = $r->bi_contact_id !== null
            ? app(BiIntegrationAccess::class)->allows($r->organisation_id) && app(BiEligibilityService::class)->hasCurrentApproval($r)
            : $contact && $contact->email === $r->email && app(EligibilityService::class)->eligibleForAudience($contact, $c->audience_type, $c->audience_id, $c->snapshot['audience']['rules'] ?? null);
        if ($c->status !== 'processing' || Organisation::whereKey($c->organisation_id)->value('status') !== 'active' || ! $eligible || Suppression::where('organisation_id', $r->organisation_id)->where('email', strtolower(trim($r->email)))->exists() || app(ProviderReadiness::class)->errors($c, true)) {
            $diagnostic = $r->bi_contact_id && (! app(BiIntegrationAccess::class)->allows($r->organisation_id) || ! app(BiEligibilityService::class)->hasCurrentApproval($r)) ? 'bi_eligibility_stale' : 'pre_submission_guard';
            $this->finish($attempt, new SubmissionResult('not_submitted', '', null, $diagnostic));

            return;
        }
        $unsubscribe = app(UnsubscribeService::class);
        $values = [...$r->personalisation, 'sender_name' => $c->snapshot['sender_name'], 'sender_address' => $c->snapshot['sender_address'], 'unsubscribe_url' => $c->snapshot['unsubscribe_base'].$unsubscribe->urlForRecipient($r)];
        $content = app(EmailContentService::class);
        $oneClick = $c->snapshot['unsubscribe_base'].$unsubscribe->oneClickUrlForRecipient($r);
        $plain = $content->personaliseText($c->snapshot['text_body'], $values);
        if (! str_contains($c->snapshot['text_body'], '{{sender_address}}')) {
            $plain .= "\n\n".$c->snapshot['sender_name']."\n".$c->snapshot['sender_address'];
        }
        $provider = $c->snapshot['delivery_mode'] === 'smtp_live' ? 'smtp' : 'sendgrid';
        $credential = $c->snapshot[$provider.'_credential'] ?? null;
        $message = new DeliveryMessage($attempt->correlation_id, $r->email, $c->snapshot['sender_email'], $c->snapshot['subject'], $content->render($c->snapshot['html'], $values, $c->snapshot['preview_text'] ?? ''), $plain, $c->snapshot['reply_to'] ?? null, $c->snapshot['delivery_mode'] === 'sendgrid_sandbox', (bool) $c->live_authorised_at, (bool) $c->snapshot['open_tracking'], (bool) $c->snapshot['click_tracking'], ['List-Unsubscribe' => '<'.$oneClick.'>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'], $c->snapshot['sender_name'], $c->organisation_id, $credential);
        try {
            $result = $c->snapshot['delivery_mode'] === 'smtp_live'
                ? app(SmtpDeliveryProvider::class)->submit($message, $attempt->number)
                : app(SendGridDeliveryProvider::class)->submit($message, $attempt->number);
        } catch (WarmupSubmissionBlocked $e) {
            $result = $e->reason === 'warmup_daily_limit_reached'
                ? new SubmissionResult('deferred', '', null, $e->reason, $e->retryAfter)
                : new SubmissionResult('not_submitted', '', null, $e->reason);
        } catch (PilotSubmissionBlocked $e) {
            $result = new SubmissionResult('not_submitted', '', null, $e->getMessage());
        } catch (\Throwable) {
            $result = new SubmissionResult('uncertain', '', null, 'submission_interrupted');
        }
        $this->finish($attempt, $result);
    }

    public function finish(DeliveryAttempt $attempt, SubmissionResult $result): void
    {
        $campaignId = DB::transaction(function () use ($attempt, $result) {
            $initial = CampaignRecipient::findOrFail($attempt->campaign_recipient_id);
            $c = Campaign::whereKey($initial->campaign_id)->lockForUpdate()->firstOrFail();
            $r = CampaignRecipient::whereKey($initial->id)->lockForUpdate()->firstOrFail();
            $a = DeliveryAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            // A signed webhook can establish acceptance before the HTTP acknowledgement is persisted.
            if ($a->outcome === 'accepted') {
                if ($result->httpStatus) {
                    $a->update(['http_status' => $result->httpStatus, 'finished_at' => now()]);
                }

                return $c->id;
            }
            if (! in_array($a->outcome, ['submitting', 'uncertain'])) {
                return $c->id;
            }
            $outcome = $result->outcome;
            $a->update(['outcome' => $outcome, 'provider_message_id' => $result->messageId, 'http_status' => $result->httpStatus, 'diagnostic_code' => $result->diagnostic, 'finished_at' => now()]);
            $retryableHold = $outcome === 'not_submitted' && (in_array($result->diagnostic, ['pilot_scope_blocked', 'pilot_daily_limit_reached', 'bi_eligibility_stale', 'warmup_configuration_missing', 'warmup_paused', 'warmup_attempt_already_reserved', 'warmup_batch_no_longer_approved'], true)
                || ($c->status === 'paused' && $result->diagnostic === 'pre_submission_guard'));
            $status = $retryableHold && $c->status !== 'cancelled' ? 'pending' : match ($outcome) {
                'accepted' => 'accepted','sandbox_validated' => 'sandbox_validated','uncertain' => 'uncertain','deferred' => 'deferred','not_submitted' => 'cancelled',default => 'failed'
            };
            $maxAttempts = (int) config('dispatch.'.$a->provider.'.max_attempts', 5);
            if ($status === 'deferred' && $a->number >= $maxAttempts) {
                $status = 'failed';
            }
            $next = $status === 'deferred' ? now()->addSeconds(max($result->retryAfter ?? 0, min(900, 5 * (2 ** min(7, $a->number))) + random_int(0, 10))) : null;
            $r->update([
                'status' => $status,
                'delivery_status' => match ($outcome) {
                    'accepted' => 'accepted',
                    'rejected' => 'rejected',
                    'deferred' => 'deferred',
                    'sandbox_validated' => 'sandbox_validated',
                    'not_submitted' => 'not_submitted',
                    'uncertain' => 'uncertain',
                    default => 'failed',
                },
                'provider_message_id' => $result->messageId,
                'next_attempt_at' => $next,
                'queue_reserved_at' => $next ? now() : null,
            ]);
            $liveMode = in_array($c->snapshot['delivery_mode'], ['sendgrid_live', 'smtp_live'], true);
            DeliveryEvent::firstOrCreate(['event_key' => $a->provider.'-attempt-'.$a->id], ['organisation_id' => $r->organisation_id, 'campaign_id' => $r->campaign_id, 'campaign_recipient_id' => $r->id, 'delivery_attempt_id' => $a->id, 'type' => $outcome, 'provider' => $a->provider, 'simulated' => ! $liveMode, 'occurred_at' => now(), 'provider_message_id' => $result->messageId, 'metadata' => ['http_status' => $result->httpStatus, 'diagnostic' => $result->diagnostic]]);
            if (in_array($result->diagnostic, ['warmup_configuration_missing', 'warmup_paused', 'warmup_attempt_already_reserved', 'warmup_batch_no_longer_approved'], true)) {
                if ($c->status === 'processing') {
                    $c->update(['status' => 'paused', 'paused_from' => 'processing']);
                }
                AuditLog::record('campaign.warmup_blocked', $c->organisation_id, ['campaign_id' => $c->id, 'diagnostic' => $result->diagnostic]);
            }
            if ($result->diagnostic === 'provider_authentication_failed' || str_starts_with($result->diagnostic ?? '', 'pilot_')) {
                if ($c->status === 'processing') {
                    $c->update(['status' => 'paused', 'paused_from' => 'processing']);
                }
                if ($result->diagnostic === 'provider_authentication_failed') {
                    $organisation = Organisation::whereKey($c->organisation_id)->lockForUpdate()->first();
                    if ($organisation && ! $organisation->sendgrid_warmup_paused_at) {
                        $organisation->forceFill(['sendgrid_warmup_paused_at' => now(), 'sendgrid_warmup_pause_reason' => 'SendGrid rejected a live request. Review the account and credentials before resuming.'])->save();
                        AuditLog::record('platform.sendgrid_warmup_auto_paused', $organisation->id, ['campaign_id' => $c->id]);
                    }
                }
                AuditLog::record($result->diagnostic === 'provider_authentication_failed' ? 'campaign.provider_authentication_failed' : 'campaign.pilot_blocked', $c->organisation_id, ['campaign_id' => $c->id, 'diagnostic' => $result->diagnostic]);
            }
            if ($next) {
                DeliverRecipient::dispatch($r->id)->delay($next)->afterCommit();
            }

            return $c->id;
        });
        app(CampaignService::class)->complete($campaignId);
    }

    public function reconcile(DeliveryAttempt $a, string $decision, string $evidence): void
    {
        DB::transaction(function () use ($a, $decision, $evidence) {
            $initial = CampaignRecipient::findOrFail($a->campaign_recipient_id);
            $c = Campaign::whereKey($initial->campaign_id)->lockForUpdate()->firstOrFail();
            $r = CampaignRecipient::whereKey($initial->id)->lockForUpdate()->firstOrFail();
            $a = DeliveryAttempt::whereKey($a->id)->lockForUpdate()->firstOrFail();
            abort_unless($a->outcome === 'uncertain', 422);
            if ($decision === 'confirmed_not_submitted') {
                abort_if(DeliveryEvent::where('delivery_attempt_id', $a->id)->where(fn ($q) => $q->where('event_key', 'like', 'sg-event-%')->orWhere('event_key', 'like', 'smtp-event-%'))->exists(), 422, 'Provider evidence already exists.');
                abort_unless(in_array($c->status, ['processing', 'paused']), 422);
                $r->update(['status' => 'pending', 'next_attempt_at' => null]);
            } else {
                $r->update(['status' => 'failed']);
            }
            $a->update(['outcome' => $decision, 'diagnostic_code' => 'manually_reconciled']);
            AuditLog::record('submission.reconciled', $c->organisation_id, ['attempt_id' => $a->id, 'decision' => $decision, 'evidence' => $evidence]);
        });
    }
}
