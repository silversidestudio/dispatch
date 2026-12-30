<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\BiDeliveryOutbox;
use App\Models\BiFeedbackOutbox;
use App\Models\BiListImport;
use App\Models\BiSyncState;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\DeliveryAttempt;
use App\Models\DeliveryEvent;
use App\Models\EmailTemplate;
use App\Models\MailingList;
use App\Models\Organisation;
use App\Models\Segment;
use App\Models\SendingIdentity;
use App\Services\AudienceService;
use App\Services\BiIntegrationAccess;
use App\Services\CampaignService;
use App\Services\EligibilityService;
use App\Services\EmailContentService;
use App\Services\EmailStarterTemplates;
use App\Services\SmtpDeliveryAccess;
use App\Services\SendGridWarmupGuard;
use App\Services\SendGridIssueReason;
use App\Services\UnsubscribeService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class CampaignController extends Controller
{
    private function scope(Organisation $o, Campaign $c, string $ability = 'view'): void
    {
        Gate::authorize($ability, $o);
        abort_unless($c->organisation_id === $o->id, 404);
    }

    public function index(Request $request, Organisation $organisation)
    {
        Gate::authorize('view', $organisation);
        $canUseSimulation = (bool) $request->user()->is_platform_admin;
        $view = $request->validate(['view' => 'nullable|in:active,archived,trash'])['view'] ?? 'active';
        $query = Campaign::where('organisation_id', $organisation->id);
        if ($view === 'trash') {
            $query->onlyTrashed();
        } else {
            $query->whereNull('deleted_at');
            $view === 'active' ? $query->whereNull('archived_at') : $query->whereNotNull('archived_at');
        }

        return Inertia::render('campaigns', ['company' => $organisation, 'campaigns' => $query->latest()->paginate(15)->withQueryString(), 'view' => $view, 'canManage' => Gate::allows('manageCampaigns', $organisation), 'canUseSimulation' => $canUseSimulation, 'canUseSmtp' => app(SmtpDeliveryAccess::class)->allows($organisation->id)]);
    }

    public function archive(Organisation $organisation, Campaign $campaign)
    {
        $this->scope($organisation, $campaign, 'manageCampaigns');
        abort_if(in_array($campaign->status, ['scheduled', 'processing', 'paused'], true), 422, 'Cancel or finish this campaign before archiving it.');
        $campaign->update(['archived_at' => now()]);
        AuditLog::record('campaign.archived', $organisation->id, ['campaign_id' => $campaign->id]);

        return back()->with('success', 'Campaign archived. Its delivery history and reports are retained.');
    }

    public function delete(Organisation $organisation, Campaign $campaign)
    {
        $this->scope($organisation, $campaign, 'manageCampaigns');
        abort_unless($campaign->status === 'draft' && ! $campaign->snapshot, 422, 'Only unsent draft campaigns can be deleted. Archive this campaign to keep its history.');
        $campaign->delete();
        AuditLog::record('campaign.deleted', $organisation->id, ['campaign_id' => $campaign->id]);

        return back()->with('success', 'Campaign moved to Recently deleted.');
    }

    public function restore(Organisation $organisation, int $campaign)
    {
        Gate::authorize('manageCampaigns', $organisation);
        $record = Campaign::withTrashed()->where('organisation_id', $organisation->id)->findOrFail($campaign);
        if ($record->trashed()) {
            abort_unless($record->status === 'draft' && ! $record->snapshot, 422, 'Only unsent draft campaigns can be restored from Recently deleted.');
            $record->restore();
            $record->update(['archived_at' => null]);
            AuditLog::record('campaign.restored', $organisation->id, ['campaign_id' => $record->id]);

            return back()->with('success', 'Campaign restored as a draft.');
        }

        if ($record->archived_at) {
            $record->update(['archived_at' => null]);
            AuditLog::record('campaign.unarchived', $organisation->id, ['campaign_id' => $record->id, 'status' => $record->status]);

            return back()->with('success', 'Campaign restored to Active. Its current status and delivery history are unchanged.');
        }

        return back()->with('success', 'Campaign is already active.');
    }

    public function create(Organisation $organisation)
    {
        Gate::authorize('manageCampaigns', $organisation);

        return $this->form($organisation, null);
    }

    private function form(Organisation $o, ?Campaign $c)
    {
        $priorWaveCount = $c?->campaign_series_id
            ? Campaign::where('organisation_id', $o->id)->where('campaign_series_id', $c->campaign_series_id)->whereKeyNot($c->id)->whereNotNull('snapshot')->count()
            : 0;

        return Inertia::render('campaign-editor', ['company' => $o, 'campaign' => $c, 'priorWaveCount' => $priorWaveCount, 'sendGridWarmup' => app(SendGridWarmupGuard::class)->summary($o), 'pacingIntervalHours' => (int) ($o->campaign_pacing_interval_hours ?? config('dispatch.campaign_queue.pacing_interval_hours', 7)), 'simulationPacingIntervalMinutes' => (int) ($o->simulation_pacing_interval_minutes ?? 0), 'defaultEmail' => app(EmailStarterTemplates::class)->basic($o->email_branding ?? []), 'identities' => SendingIdentity::where('organisation_id', $o->id)->whereNull('archived_at')->get(), 'lists' => MailingList::where('organisation_id', $o->id)->whereNull('archived_at')->get(['id', 'name', 'is_test']), 'segments' => Segment::where('organisation_id', $o->id)->get(['id', 'name']), 'templates' => EmailTemplate::where('organisation_id', $o->id)->get(), 'canManage' => Gate::allows('manageCampaigns', $o), 'canUseSimulation' => (bool) auth()->user()->is_platform_admin, 'canUseSmtp' => app(SmtpDeliveryAccess::class)->allows($o->id)]);
    }

    public function edit(Organisation $organisation, Campaign $campaign)
    {
        $this->scope($organisation, $campaign, 'manageCampaigns');
        abort_if($campaign->archived_at, 422, 'Restore this campaign before editing it.');
        app(CampaignService::class)->requireState($campaign, ['draft']);
        abort_if($campaign->snapshot, 422);

        return $this->form($organisation, $campaign);
    }

    public function save(Request $r, Organisation $organisation, ?Campaign $campaign = null)
    {
        Gate::authorize('manageCampaigns', $organisation);
        if ($campaign) {
            $this->scope($organisation, $campaign, 'manageCampaigns');
            abort_if($campaign->archived_at, 422, 'Restore this campaign before editing it.');
        }$d = $r->validate(['delivery_mode' => 'sometimes|in:simulation,sendgrid_sandbox,sendgrid_live,smtp_live', 'open_tracking' => 'sometimes|boolean', 'click_tracking' => 'sometimes|boolean', 'single_wave_only' => 'sometimes|boolean', 'pacing_auto_growth' => 'sometimes|boolean', 'pacing_batch_size' => ['nullable', Rule::in(Campaign::PACING_BATCH_SIZES)], 'name' => 'required|string|max:120', 'subject' => 'required|string|max:255', 'preview_text' => 'nullable|string|max:255', 'sending_identity_id' => ['required', 'integer', Rule::exists('sending_identities', 'id')->where('organisation_id', $organisation->id)->whereNull('archived_at')], 'reply_to' => 'nullable|email:rfc|max:254', 'audience_type' => 'required|in:list,segment', 'audience_id' => 'required|integer', 'html' => 'required|string|max:200000', 'text_body' => 'required|string|max:100000']);
        $summary = $r->validate(['queue_completion_notifications' => ['sometimes', 'boolean'], 'queue_daily_summary' => ['sometimes', 'boolean'], 'queue_summary_emails' => ['sometimes', 'array', 'max:10'],
            'queue_summary_emails.*' => ['required', 'email:rfc', 'max:254', 'distinct:ignore_case']]);
        $d['queue_summary_emails'] = array_values(array_unique(array_map(fn ($email) => strtolower(trim($email)), $summary['queue_summary_emails'] ?? [])));
        $d['queue_completion_notifications'] = (bool) ($summary['queue_completion_notifications'] ?? false);
        $d['queue_daily_summary'] = (bool) ($summary['queue_daily_summary'] ?? false);
        if (($d['queue_completion_notifications'] || $d['queue_daily_summary']) && ! $d['queue_summary_emails']) {
            throw ValidationException::withMessages(['queue_summary_emails' => 'Enter at least one alert email address.']);
        }
        $d['pacing_auto_growth'] = (bool) ($d['pacing_auto_growth'] ?? false);
        if ($d['pacing_auto_growth']) {
            if (($d['delivery_mode'] ?? 'sendgrid_live') !== 'sendgrid_live' || ($d['single_wave_only'] ?? false)) {
                throw ValidationException::withMessages(['pacing_auto_growth' => 'Automatic growth requires a full SendGrid campaign.']);
            }
            // Recipients are prepared in groups of 50 and combined into waves at release time.
            $d['pacing_batch_size'] = 50;
        }
        $smtpAllowed = app(SmtpDeliveryAccess::class)->allows($organisation->id);
        if (($d['delivery_mode'] ?? null) === 'smtp_live' && ! $smtpAllowed) {
            throw ValidationException::withMessages(['delivery_mode' => 'Campaign SMTP is not enabled for this workspace.']);
        }
        if (! $r->user()->is_platform_admin) {
            if (isset($d['delivery_mode']) && ! in_array($d['delivery_mode'], $smtpAllowed ? ['sendgrid_live', 'smtp_live'] : ['sendgrid_live'], true)) {
                throw ValidationException::withMessages(['delivery_mode' => 'Choose an enabled live delivery service for this workspace.']);
            }
            $d['delivery_mode'] ??= 'sendgrid_live';
        }
        $d += ['delivery_mode' => 'sendgrid_live', 'open_tracking' => false, 'click_tracking' => false, 'single_wave_only' => false];
        if ($d['delivery_mode'] === 'sendgrid_live' && empty($d['pacing_batch_size'])) {
            throw ValidationException::withMessages(['pacing_batch_size' => 'Choose a SendGrid batch size before preparing this campaign.']);
        }
        if (($d['single_wave_only'] ?? false) && in_array($d['delivery_mode'], ['sendgrid_live', 'smtp_live'], true) && empty($d['pacing_batch_size'])) {
            throw ValidationException::withMessages(['pacing_batch_size' => 'Choose the group size before limiting this campaign to one group.']);
        }
        $simulationPacingMinutes = (int) ($organisation->simulation_pacing_interval_minutes ?? 0);
        if ($d['delivery_mode'] === 'simulation' && $simulationPacingMinutes > 0 && empty($d['pacing_batch_size'])) {
            throw ValidationException::withMessages(['pacing_batch_size' => 'Choose a batch size to run a paced simulation.']);
        }
        if (($d['single_wave_only'] ?? false) && $d['delivery_mode'] === 'simulation' && ($simulationPacingMinutes < 1 || empty($d['pacing_batch_size']))) {
            throw ValidationException::withMessages(['single_wave_only' => 'Choose a simulation interval and batch size in Workspace settings before limiting a simulation to one group.']);
        }
        if (($d['single_wave_only'] ?? false) && ! in_array($d['delivery_mode'], ['sendgrid_live', 'smtp_live', 'simulation'], true)) {
            throw ValidationException::withMessages(['single_wave_only' => 'Single-group sending is available for live delivery or paced simulation.']);
        }
        app(AudienceService::class)->query($organisation->id, $d['audience_type'], $d['audience_id']);
        if ($d['delivery_mode'] === 'sendgrid_live') {
            $warmup = app(SendGridWarmupGuard::class);
            if ($warmup->configurationError($organisation)) {
                throw ValidationException::withMessages(['pacing_batch_size' => 'SendGrid warm-up is not configured for this workspace. Ask the platform administrator to check the account type and warm-up status.']);
            }
            if (! in_array((int) $d['pacing_batch_size'], $warmup->allowedBatchSizes($organisation), true)) {
                throw ValidationException::withMessages(['pacing_batch_size' => 'Choose a batch size within the current automatic SendGrid warm-up stage.']);
            }
        }
        $pacingApplies = in_array($d['delivery_mode'], ['sendgrid_live', 'smtp_live'], true)
            || ($d['delivery_mode'] === 'simulation' && $simulationPacingMinutes > 0);
        $d['pacing_batch_size'] = $pacingApplies && ! empty($d['pacing_batch_size']) ? (int) $d['pacing_batch_size'] : null;
        $d['html'] = app(EmailContentService::class)->clean($d['html']);
        $c = DB::transaction(function () use ($campaign, $organisation, $d, $r) {
            if ($campaign) {
                $c = Campaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
                app(CampaignService::class)->requireState($c, ['draft']);
                abort_if($c->snapshot, 422);
                $c->update($d);
            } else {
                $c = Campaign::create(['organisation_id' => $organisation->id, 'created_by' => $r->user()->id, 'campaign_series_id' => (string) Str::uuid(), 'status' => 'draft', ...$d]);
            }AuditLog::record('campaign.saved', $organisation->id, ['campaign_id' => $c->id]);

            return $c;
        });

        return redirect("/organisations/$organisation->id/campaigns/$c->id")->with('success', 'Campaign draft saved.');
    }

    public function show(Request $request, Organisation $organisation, Campaign $campaign)
    {
        $this->scope($organisation, $campaign);
        $filters = $request->validate([
            'events_per_page' => ['sometimes', 'in:10,50,100'],
            'history_per_page' => ['sometimes', 'in:10,50,100'],
        ]);
        $eventsPerPage = (int) ($filters['events_per_page'] ?? 10);
        $historyPerPage = (int) ($filters['history_per_page'] ?? 10);
        $stats = $this->stats($campaign);
        $warmup = app(SendGridWarmupGuard::class)->summary($organisation);
        $campaignHold = null;
        if (($campaign->snapshot['delivery_mode'] ?? $campaign->delivery_mode) === 'sendgrid_live'
            && in_array($campaign->status, ['processing', 'paused'], true)) {
            $waiting = (int) $stats['not_yet_queued'] + (int) $stats['queued_for_horizon'];
            if ($warmup['configuration_error']) {
                $campaignHold = [
                    'reason' => $warmup['health_hold_reason'] ? 'Health review required. '.$warmup['health_hold_reason'] : $warmup['configuration_error'],
                    'next_at' => null,
                    'review_at' => $warmup['health_hold_at'] ? $warmup['next_health_review_at'] : null,
                    'health_review' => $warmup['health_hold_at'] && $warmup['health'] ? [
                        'window_days' => $warmup['health']['window_days'],
                        'counts' => $warmup['health']['counts'],
                        'checked_at' => $warmup['health_checked_at'],
                    ] : null,
                ];
            } elseif ($campaign->status === 'paused') {
                $campaignHold = ['reason' => 'This campaign is paused and must be resumed by a user.', 'next_at' => null];
            } elseif ($waiting > 0 && $warmup['daily_remaining'] === 0) {
                $next = now('UTC')->startOfDay()->addDay();
                if ($campaign->pacing_next_batch_at && $campaign->pacing_next_batch_at->gt($next)) {
                    $next = $campaign->pacing_next_batch_at;
                }
                $campaignHold = ['reason' => 'The workspace has reached its daily SendGrid warm-up allowance.', 'next_at' => $campaign->status === 'processing' ? $next->toIso8601String() : null];
            } elseif ($campaign->status === 'processing' && $campaign->pacing_next_batch_at?->isFuture()) {
                $campaignHold = ['reason' => 'Waiting for the next sending batch.', 'next_at' => $campaign->pacing_next_batch_at->toIso8601String()];
            } elseif ($waiting > 0 && (int) $stats['submitting'] === 0 && (int) $stats['queued_for_horizon'] === 0
                && ! $campaign->recipients()->where('status', 'pending')->exists()) {
                $retryAt = $campaign->recipients()->where('status', 'deferred')->min('next_attempt_at');
                if ($retryAt && Carbon::parse($retryAt)->isFuture()) {
                    $campaignHold = ['reason' => 'Waiting for a scheduled retry.', 'next_at' => Carbon::parse($retryAt)->toIso8601String()];
                }
            }
        }
        $processingStartedAt = AuditLog::where('organisation_id', $organisation->id)
            ->where('action', 'campaign.processing')
            ->where('metadata->campaign_id', $campaign->id)
            ->oldest('created_at')
            ->value('created_at');

        $canUseBi = app(BiIntegrationAccess::class)->allows($organisation->id);
        $biOps = $canUseBi ? [
            'held_recipients' => $campaign->recipients()->whereNotNull('bi_contact_id')->whereIn('status', ['pending', 'deferred'])->where(fn ($q) => $q->whereNull('bi_approval_status')->orWhere('bi_approval_status', '!=', 'approved'))->count(),
            'suppression_feedback_waiting' => BiFeedbackOutbox::where('organisation_id', $organisation->id)->whereIn('status', ['pending', 'conflict', 'rejected'])->count(),
            'delivery_feedback_waiting' => BiDeliveryOutbox::where('organisation_id', $organisation->id)->whereIn('status', ['pending', 'conflict', 'rejected'])->count(),
            'last_sync_at' => BiSyncState::where('organisation_id', $organisation->id)->value('last_success_at'),
        ] : null;

        return Inertia::render('campaign-detail', [
            'notificationHistory' => DB::table('campaign_notification_outbox as o')
                ->leftJoin('organisation_user as m', fn ($join) => $join->on('m.user_id', '=', 'o.user_id')->on('m.organisation_id', '=', 'o.organisation_id'))
                ->leftJoin('users as u', 'u.id', '=', 'm.user_id')
                ->where('o.organisation_id', $organisation->id)->where('o.campaign_id', $campaign->id)
                ->select(['o.id', 'o.event', 'o.status', 'o.sent_at', 'o.created_at', 'u.name as member_name'])
                ->orderByDesc('o.id')->paginate(10, ['*'], 'alerts_page')->withQueryString(),
            'queueSummaries' => DB::table('campaign_queue_summaries as s')
                ->where('s.organisation_id', $organisation->id)->where('s.campaign_id', $campaign->id)
                ->select(['s.id', 's.first_batch', 's.last_batch', 's.status', 's.finished_at', 's.report_at', 's.report_mode', 's.notify_on_finish', 's.daily_summary'])
                ->selectSub(DB::table('campaign_queue_summary_deliveries as d')->whereColumn('d.campaign_queue_summary_id', 's.id')->where('d.status', 'sent')->selectRaw('COUNT(*)'), 'sent_count')
                ->selectSub(DB::table('campaign_queue_summary_deliveries as d')->whereColumn('d.campaign_queue_summary_id', 's.id')->whereIn('d.status', ['failed', 'uncertain'])->selectRaw('COUNT(*)'), 'attention_count')
                ->orderByDesc('s.id')->paginate(10, ['*'], 'summaries_page')->withQueryString(),
            'company' => $organisation,
            'campaign' => $campaign,
            'pacingIntervalHours' => (int) ($campaign->snapshot['pacing']['interval_hours'] ?? $organisation->campaign_pacing_interval_hours ?? config('dispatch.campaign_queue.pacing_interval_hours', 7)),
            'simulationPacingIntervalMinutes' => (int) ($campaign->snapshot['pacing']['interval_minutes'] ?? $organisation->simulation_pacing_interval_minutes ?? 0),
            'sendGridWarmup' => $warmup,
            'campaignHold' => $campaignHold,
            'preflight' => app(CampaignService::class)->preflight($campaign),
            'stats' => $stats,
            'lastSendGridFeedbackAt' => ($campaign->snapshot['delivery_mode'] ?? $campaign->delivery_mode) === 'sendgrid_live'
                ? $campaign->recipients()->whereNotNull('last_provider_event_at')->max('last_provider_event_at')
                : null,
            'processingStartedAt' => $processingStartedAt,
            'recipients' => $campaign->recipients()->orderBy('id')->paginate(25)->withQueryString(),
            'events' => DeliveryEvent::where('organisation_id', $organisation->id)->where('campaign_id', $campaign->id)->latest('id')->paginate($eventsPerPage, ['*'], 'events_page')->withQueryString(),
            'deliveryIssues' => DeliveryEvent::query()
                ->where('delivery_events.organisation_id', $organisation->id)->where('delivery_events.campaign_id', $campaign->id)
                ->where('delivery_events.provider', 'sendgrid')->where('delivery_events.simulated', false)
                ->where('delivery_events.event_key', 'like', 'sg-event-%')
                ->whereIn('delivery_events.type', ['blocked', 'dropped', 'bounce', 'deferred', 'spamreport'])
                ->leftJoin('campaign_recipients', 'campaign_recipients.id', '=', 'delivery_events.campaign_recipient_id')
                ->where('campaign_recipients.organisation_id', $organisation->id)
                ->select('delivery_events.*', 'campaign_recipients.email as recipient_email')->latest('delivery_events.id')
                ->paginate(10, ['*'], 'issues_page')->withQueryString()
                ->through(fn ($event) => [
                    'id' => $event->id, 'type' => $event->type, 'email' => $event->recipient_email,
                    'occurred_at' => $event->occurred_at,
                    'smtp_code' => $event->metadata['smtp_code'] ?? null,
                    'diagnostic' => $event->metadata['diagnostic'] ?? null,
                    'reason' => SendGridIssueReason::label($event->metadata['block_category'] ?? $event->metadata['issue_code'] ?? null, $event->type),
                ]),
            'history' => AuditLog::where('organisation_id', $organisation->id)->where('metadata->campaign_id', $campaign->id)->orderByDesc('id')->paginate($historyPerPage, ['*'], 'history_page')->withQueryString(),
            'eventsPerPage' => $eventsPerPage,
            'historyPerPage' => $historyPerPage,
            'canManage' => Gate::allows('manageCampaigns', $organisation),
            'canUseSimulation' => (bool) $request->user()->is_platform_admin,
            'canUseSmtp' => app(SmtpDeliveryAccess::class)->allows($organisation->id),
            'canUseBi' => $canUseBi,
            'biOps' => $biOps,
            'biImport' => $campaign->bi_list_id ? BiListImport::where('organisation_id', $organisation->id)->where('campaign_id', $campaign->id)->where('bi_list_id', $campaign->bi_list_id)->first(['id', 'bi_list_id', 'list_name', 'status', 'eligibility_status', 'imported_count', 'duplicate_count', 'page_count', 'error_code', 'completed_at']) : null,
        ]);
    }

    public function stats(Campaign $c): array
    {
        $recipientStates = $c->recipients()->selectRaw('status, COUNT(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');
        $attemptStats = DeliveryAttempt::where('organisation_id', $c->organisation_id)
            ->whereIn('campaign_recipient_id', $c->recipients()->select('id'))
            ->selectRaw('COUNT(*) as attempts, SUM(CASE WHEN number > 1 THEN 1 ELSE 0 END) as retries')
            ->first();
        $providerEvents = DeliveryEvent::where('organisation_id', $c->organisation_id)
            ->where('campaign_id', $c->id)
            ->whereIn('provider', ['sendgrid', 'smtp'])
            ->where('simulated', false)
            ->selectRaw('type, COUNT(DISTINCT campaign_recipient_id) as aggregate')
            ->groupBy('type')
            ->pluck('aggregate', 'type');
        $processed = $recipientStates->except(['pending', 'deferred', 'submitting', 'uncertain'])->sum();
        $eligibleAtSnapshot = $recipientStates->sum();
        $waitingRecipients = (int) ($recipientStates['pending'] ?? 0) + (int) ($recipientStates['deferred'] ?? 0);
        $queuedRecipients = $c->recipients()
            ->whereIn('status', ['pending', 'deferred'])
            ->whereNotNull('queue_reserved_at')
            ->count();
        $provider = $c->snapshot['provider'] ?? 'sendgrid';
        $deliveryMode = $c->snapshot['delivery_mode'] ?? $c->delivery_mode;
        $queueProgress = $c->recipients()
            ->selectRaw('SUM(CASE WHEN horizon_enqueued_at IS NOT NULL THEN 1 ELSE 0 END) as handed_to_horizon')
            ->selectRaw("SUM(CASE WHEN status = 'accepted' AND delivery_status NOT IN ('delivered', 'bounce', 'blocked', 'dropped', 'rejected', 'suppressed', 'failed', 'not_submitted', 'spamreport', 'unsubscribe', 'group_unsubscribe') THEN 1 ELSE 0 END) as awaiting_sendgrid_feedback")
            ->first();
        $handedToHorizon = (int) ($queueProgress->handed_to_horizon ?? 0);
        $awaitingSendGridFeedback = $deliveryMode === 'sendgrid_live' ? (int) ($queueProgress->awaiting_sendgrid_feedback ?? 0) : 0;
        $submissionLimit = in_array($provider, ['sendgrid', 'smtp'], true)
            ? (int) config("dispatch.$provider.per_minute", 30)
            : null;

        return [
            'audience_at_snapshot' => $c->audience_count,
            'snapshot_processed' => (int) $c->recipient_snapshot_processed,
            'snapshot_eligible' => (int) $c->recipient_snapshot_eligible,
            'suppressed_at_snapshot' => $c->snapshot['suppressed_at_snapshot'] ?? 0,
            'other_ineligible_at_snapshot' => $c->snapshot['other_ineligible_at_snapshot'] ?? 0,
            'eligible_at_snapshot' => (int) $eligibleAtSnapshot,
            'excluded_at_snapshot' => $c->excluded_count,
            'simulated_attempts' => (int) ($attemptStats->attempts ?? 0),
            'simulated_acceptances' => (int) ($recipientStates['accepted'] ?? 0),
            'api_acceptances' => (int) ($recipientStates['accepted'] ?? 0),
            'submission_attempts' => (int) ($attemptStats->attempts ?? 0),
            'queued_for_horizon' => $queuedRecipients,
            'handed_to_horizon' => $handedToHorizon,
            'not_yet_queued' => max(0, $waitingRecipients - $queuedRecipients),
            'submission_limit_per_minute' => $submissionLimit,
            'recipients_accepted' => (int) ($recipientStates['accepted'] ?? 0),
            'awaiting_sendgrid_feedback' => $awaitingSendGridFeedback,
            'recipients_delivered' => (int) ($providerEvents['delivered'] ?? 0),
            'recipients_deferred_by_provider' => (int) ($providerEvents['deferred'] ?? 0),
            'recipients_bounced' => (int) ($providerEvents['bounce'] ?? 0) + (int) ($providerEvents['hard_bounce'] ?? 0),
            'recipients_blocked' => (int) ($providerEvents['blocked'] ?? 0) + (int) ($providerEvents['sender_rejected'] ?? 0),
            'recipients_dropped' => (int) ($providerEvents['dropped'] ?? 0),
            'recipients_complained' => (int) ($providerEvents['spamreport'] ?? 0) + (int) ($providerEvents['complaint'] ?? 0),
            'recipients_unsubscribed' => (int) ($providerEvents['unsubscribe'] ?? 0) + (int) ($providerEvents['group_unsubscribe'] ?? 0),
            'sandbox_validated' => (int) ($recipientStates['sandbox_validated'] ?? 0),
            'failed' => (int) ($recipientStates['failed'] ?? 0),
            'uncertain' => (int) ($recipientStates['uncertain'] ?? 0),
            'suppressed_before_submission' => (int) ($recipientStates['suppressed'] ?? 0),
            'previously_sent_in_series' => (int) ($c->snapshot['series_excluded_at_snapshot'] ?? 0),
            'submitting' => (int) ($recipientStates['submitting'] ?? 0),
            'retries' => (int) ($attemptStats->retries ?? 0),
            'pending_or_deferred' => $waitingRecipients,
            'processed' => (int) $processed,
        ];
    }

    public function ready(Organisation $organisation, Campaign $campaign)
    {
        $this->scope($organisation, $campaign, 'manageCampaigns');
        abort_unless(auth()->user()->is_platform_admin || in_array($campaign->delivery_mode, ['sendgrid_live', 'smtp_live'], true), 403);
        app(CampaignService::class)->ready($campaign);

        return back()->with('success', 'Campaign is ready for the selected delivery mode.');
    }

    public function schedule(Request $r, Organisation $organisation, Campaign $campaign)
    {
        $this->scope($organisation, $campaign, 'manageCampaigns');
        abort_unless($r->user()->is_platform_admin || in_array($campaign->delivery_mode, ['sendgrid_live', 'smtp_live'], true), 403);
        $d = $r->validate(['scheduled_at' => 'nullable|date|after_or_equal:now', 'confirmation' => 'nullable|in:SEND']);
        $when = isset($d['scheduled_at']) ? Carbon::parse($d['scheduled_at']) : now();
        app(CampaignService::class)->schedule($campaign, $when, ($d['confirmation'] ?? '') === 'SEND');

        return back()->with('success', 'Campaign accepted for background preparation. Progress will appear here, and we’ll email you when sending starts and finishes.');
    }

    public function pause(Organisation $organisation, Campaign $campaign)
    {
        $this->scope($organisation, $campaign, 'manageCampaigns');
        app(CampaignService::class)->pause($campaign);

        return back()->with('success', 'Campaign paused. In-flight requests cannot be recalled.');
    }

    public function resume(Organisation $organisation, Campaign $campaign)
    {
        $this->scope($organisation, $campaign, 'manageCampaigns');
        app(CampaignService::class)->resume($campaign);

        return back()->with('success', 'Campaign resumed.');
    }

    public function cancel(Organisation $organisation, Campaign $campaign)
    {
        $this->scope($organisation, $campaign, 'manageCampaigns');
        app(CampaignService::class)->cancel($campaign);

        return back()->with('success', 'Campaign cancelled. Recorded attempts remain in history.');
    }

    public function prepareTest(Request $r, Organisation $organisation, Campaign $campaign)
    {
        $this->scope($organisation, $campaign, 'manageCampaigns');
        $testModes = ['sendgrid_live'];
        if ($r->user()->is_platform_admin) {
            $testModes = [...$testModes, 'simulation', 'sendgrid_sandbox'];
        }
        if (app(SmtpDeliveryAccess::class)->allows($organisation->id)) {
            $testModes[] = 'smtp_live';
        }
        $d = $r->validate(['email' => 'required|email:rfc|max:254', 'mode' => ['required', Rule::in($testModes)], 'confirmation' => 'required|in:PREPARE']);
        $contact = Contact::where('organisation_id', $organisation->id)->where('email', strtolower(trim($d['email'])))->first();
        if (! $contact || ! app(EligibilityService::class)->eligible($contact)) {
            throw ValidationException::withMessages(['email' => 'Choose an existing eligible, unsuppressed company contact with permission for this test.']);
        }
        $copy = DB::transaction(function () use ($campaign, $organisation, $contact, $d) {
            $list = MailingList::create(['organisation_id' => $organisation->id, 'name' => 'Test audience '.Str::uuid(), 'description' => 'Explicit single-recipient test audience; membership does not establish eligibility.', 'is_test' => true]);
            $list->contacts()->attach($contact->id);
            $copy = $campaign->replicate(['snapshot', 'scheduled_at', 'completed_at', 'live_authorised_at']);
            $copy->fill(['name' => mb_substr('TEST — '.$campaign->name, 0, 120), 'status' => 'draft', 'audience_type' => 'list', 'audience_id' => $list->id, 'audience_count' => 0, 'excluded_count' => 0, 'delivery_mode' => $d['mode'], 'single_wave_only' => false, 'campaign_series_id' => (string) Str::uuid(), 'open_tracking' => false, 'click_tracking' => false, 'created_by' => auth()->id()]);
            $copy->save();
            AuditLog::record('campaign.test_prepared', $organisation->id, ['campaign_id' => $copy->id, 'source_campaign_id' => $campaign->id, 'contact_id' => $contact->id, 'mode' => $d['mode']]);

            return $copy;
        });

        return redirect("/organisations/$organisation->id/campaigns/$copy->id")->with('success', 'Single-recipient test draft prepared. Review, mark ready and schedule explicitly; no request has been submitted.');
    }

    public function duplicate(Organisation $organisation, Campaign $campaign)
    {
        $this->scope($organisation, $campaign, 'manageCampaigns');
        $copy = DB::transaction(function () use ($campaign, $organisation) {
            $source = Campaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            $seriesId = $source->campaign_series_id ?: (string) Str::uuid();
            if (! $source->campaign_series_id) {
                $source->update(['campaign_series_id' => $seriesId]);
            }
            $copy = $source->replicate(['snapshot', 'scheduled_at', 'completed_at', 'live_authorised_at', 'queue_summary_emails', 'queue_completion_notifications', 'queue_daily_summary']);
            $copy->fill(['campaign_series_id' => $seriesId, 'status' => 'draft', 'name' => mb_substr($source->name.' (copy)', 0, 120), 'audience_count' => 0, 'excluded_count' => 0, 'created_by' => auth()->id(), 'pacing_current_batch' => 1, 'pacing_next_batch_at' => null, 'recipient_snapshot_status' => 'complete', 'recipient_snapshot_cursor' => null, 'recipient_snapshot_max_contact_id' => null, 'recipient_snapshot_started_at' => null, 'recipient_snapshot_finished_at' => null, 'recipient_snapshot_processed' => 0, 'recipient_snapshot_eligible' => 0, 'recipient_snapshot_error' => null, 'pacing_assignment_status' => 'complete', 'pacing_assignment_cursor' => 0, 'pacing_assignment_processed' => 0]);
            $copy->save();
            AuditLog::record('campaign.duplicated', $organisation->id, ['campaign_id' => $copy->id, 'source_campaign_id' => $source->id]);

            return $copy;
        });

        return redirect("/organisations/$organisation->id/campaigns/$copy->id/edit");
    }

    public function sendToRemaining(Organisation $organisation, Campaign $campaign)
    {
        $this->scope($organisation, $campaign, 'manageCampaigns');
        abort_unless(in_array($campaign->status, ['completed', 'cancelled', 'failed'], true), 422, 'Finish or cancel the current campaign wave before preparing another one.');
        $deliveryMode = $campaign->snapshot['delivery_mode'] ?? null;
        abort_unless(in_array($deliveryMode, ['sendgrid_live', 'smtp_live', 'simulation'], true), 422, 'Follow-up groups are available for live campaigns or paced simulations.');
        abort_unless($deliveryMode !== 'simulation' || (int) ($campaign->snapshot['pacing']['interval_minutes'] ?? 0) > 0, 422, 'Enable a simulation interval in Workspace settings before creating a follow-up simulation group.');
        abort_unless(in_array($campaign->status, ['cancelled', 'failed'], true) || (bool) ($campaign->snapshot['single_wave_only'] ?? false), 422, 'This campaign already covered its full audience.');
        abort_unless(($campaign->snapshot['audience']['type'] ?? null) !== 'bi_list', 422, 'Follow-up waves for this audience type are not available yet.');

        $copy = DB::transaction(function () use ($campaign, $organisation) {
            $source = Campaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            $seriesId = $source->campaign_series_id ?: (string) Str::uuid();
            $anotherActiveWave = Campaign::where('organisation_id', $organisation->id)
                ->where('campaign_series_id', $seriesId)
                ->whereKeyNot($source->id)
                ->whereIn('status', ['scheduled', 'processing', 'paused'])
                ->exists();
            abort_if($anotherActiveWave, 422, 'Another wave in this series is still active. Finish or cancel it before starting the next wave.');
            if (! $source->campaign_series_id) {
                $source->update(['campaign_series_id' => $seriesId]);
            }

            $copy = $source->replicate(['snapshot', 'scheduled_at', 'completed_at', 'live_authorised_at', 'queue_summary_emails', 'queue_completion_notifications', 'queue_daily_summary']);
            $copy->fill(['campaign_series_id' => $seriesId, 'status' => 'draft', 'name' => mb_substr($source->name.' (next group)', 0, 120), 'audience_count' => 0, 'excluded_count' => 0, 'created_by' => auth()->id(), 'pacing_current_batch' => 1, 'pacing_next_batch_at' => null, 'recipient_snapshot_status' => 'complete', 'recipient_snapshot_cursor' => null, 'recipient_snapshot_max_contact_id' => null, 'recipient_snapshot_started_at' => null, 'recipient_snapshot_finished_at' => null, 'recipient_snapshot_processed' => 0, 'recipient_snapshot_eligible' => 0, 'recipient_snapshot_error' => null, 'pacing_assignment_status' => 'complete', 'pacing_assignment_cursor' => 0, 'pacing_assignment_processed' => 0]);
            $copy->save();
            AuditLog::record('campaign.next_group_prepared', $organisation->id, ['campaign_id' => $copy->id, 'source_campaign_id' => $source->id]);

            return $copy;
        });

        return redirect("/organisations/$organisation->id/campaigns/$copy->id/edit")
            ->with('success', 'A follow-up draft is ready. Recipients processed in the earlier group will be skipped automatically.');
    }

    public function preview(Organisation $organisation, Campaign $campaign)
    {
        $this->scope($organisation, $campaign);
        $s = $campaign->snapshot;
        $identity = SendingIdentity::where('organisation_id', $organisation->id)->findOrFail($campaign->sending_identity_id);
        $values = ['first_name' => 'Alex', 'last_name' => 'Example', 'email' => 'preview@example.test', 'sender_name' => $s['sender_name'] ?? $identity->name, 'sender_address' => $s['sender_address'] ?? $organisation->postal_address ?? 'Address required', 'unsubscribe_url' => '#preview-only'];

        return response(app(EmailContentService::class)->render($s['html'] ?? $campaign->html, $values, $s['preview_text'] ?? $campaign->preview_text ?? ''))->header('Content-Security-Policy', "default-src 'none'; img-src 'self' https:; style-src 'unsafe-inline'; sandbox")->header('Referrer-Policy', 'no-referrer');
    }

    public function audience(Request $r, Organisation $organisation)
    {
        Gate::authorize('view', $organisation);
        $d = $r->validate(['type' => 'required|in:list,segment', 'id' => 'required|integer', 'campaign_id' => 'nullable|integer']);
        $total = app(AudienceService::class)->query($organisation->id, $d['type'], $d['id'])->count();
        $eligibleQuery = app(AudienceService::class)->query($organisation->id, $d['type'], $d['id'], true);
        $eligible = (clone $eligibleQuery)->count();
        $previouslySent = 0;

        if (! empty($d['campaign_id'])) {
            $campaign = Campaign::where('organisation_id', $organisation->id)->where('status', 'draft')->findOrFail($d['campaign_id']);
            $remainingQuery = app(\App\Services\CampaignSeriesExclusion::class)->apply(clone $eligibleQuery, $campaign);
            $eligibleAfterExclusion = $remainingQuery->count();
            $previouslySent = max(0, $eligible - $eligibleAfterExclusion);
            $eligible = $eligibleAfterExclusion;
        }

        return response()->json(['total' => $total, 'eligible' => $eligible, 'previously_sent' => $previouslySent]);
    }

    public function unsubscribe(Organisation $organisation, Campaign $campaign, CampaignRecipient $recipient)
    {
        abort_unless(auth()->user()?->is_platform_admin, 403);
        $this->scope($organisation, $campaign);
        abort_unless($recipient->campaign_id === $campaign->id && $recipient->organisation_id === $organisation->id, 404);
        $service = app(UnsubscribeService::class);
        if ($recipient->contact_id) {
            $contact = Contact::where('organisation_id', $organisation->id)->where('email', $recipient->email)->findOrFail($recipient->contact_id);

            return response()->json(['url' => $service->url($contact, $recipient)]);
        }

        return response()->json(['url' => $service->urlForRecipient($recipient)]);
    }

    public function reporting(Organisation $organisation)
    {
        Gate::authorize('view', $organisation);
        $canUseSimulation = (bool) auth()->user()->is_platform_admin;
        $campaigns = Campaign::where('organisation_id', $organisation->id)->whereNotNull('snapshot')->latest()->limit(30)->get();

        return Inertia::render('reports', ['company' => $organisation, 'reports' => $campaigns->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'status' => $c->status, 'mode' => $c->snapshot['delivery_mode'] ?? 'simulation', 'date' => $c->created_at, ...$this->stats($c)]), 'canUseSimulation' => $canUseSimulation]);
    }
}
