# Campaign lifecycle

## States

`draft → ready → scheduled → processing → completed`

Draft/ready/scheduled/processing campaigns may be cancelled. Infrastructure/provider-authorisation failures can result in failed processing. Individual simulated recipient rejections do not make the whole campaign fail: a completed campaign means every snapshotted recipient has a terminal result, not that every recipient was accepted.

Only drafts without a snapshot can be edited. Duplicate creates a new draft with no recipient snapshot or delivery history. A ready campaign can be duplicated to revise it. Illegal transitions are rejected on the server under transactional campaign locks.

## Pre-flight

Required: active company, company postal address, tenant-owned sender identity, non-empty subject/HTML/plain text, sender-address footer placeholder, unsubscribe placeholder in both bodies, a valid tenant-owned list/segment and at least one eligible contact. The campaign recipient cap defaults to 65,000 and is configurable. Unknown eligibility, suppression and archived contacts are excluded. Simulation remains the default; SendGrid sandbox/live use separate explicit modes and the Phase 1C gates below. A successful simulation never verifies a sender.

## Snapshot and scheduling

Scheduling saves an immutable copy of the content, sender details, reply-to, postal address and audience rules, then hands recipient preparation to the background queue. A contact-ID ceiling prevents contacts created after scheduling from entering the snapshot. The worker creates unique campaign/contact rows and queued events in resumable batches, with a saved cursor; sending waits for the snapshot to finish. Once created, each recipient keeps the exact address and personalisation selected for that campaign. The pre-submission checks still enforce current eligibility and suppression. As with any asynchronous snapshot, changes to list membership or eligibility while a large snapshot is still being built may affect contacts not yet processed; once preparation finishes, later list changes cannot add recipients.

The UI converts a scheduled browser-local time to an ISO timestamp; storage and jobs use UTC. Leave the date empty to initiate the selected delivery mode immediately. Scheduling records the campaign content and audience rules, then queues recipient snapshot creation in the background. Recipient records are built in resumable batches; sending cannot start until that snapshot is complete. The campaign page shows snapshot progress.

When due, `dispatch:tick` moves the campaign into processing and starts a background fan-out job. The fan-out job selects recipients in bounded chunks and bulk-enqueues their jobs to Horizon, then immediately continues with the next chunk. `DISPATCH_CAMPAIGN_ENQUEUE_BATCH_SIZE` controls chunk size (default 1,000, maximum 5,000); it is not a per-minute sending limit. The Horizon supervisor prioritises the short `campaign-control` jobs so large campaigns can be queued without waiting behind their own recipient jobs. The scheduler also recovers reserved work after worker or scheduler restarts. Cancellation leaves prior attempts/events in history and stops remaining work.

The previous `DISPATCH_CAMPAIGN_MAX_JOBS_PER_TICK` and `DISPATCH_CAMPAIGN_DISPATCH_BATCH_SIZE` settings no longer limit queue fan-out and can be removed from server environment files. `DISPATCH_CAMPAIGN_ENQUEUE_BATCH_SIZE` controls only the size of each fast Redis queueing chunk (default 1,000; maximum 5,000); it is not a per-minute cap. After deploying, refresh Laravel's cached configuration and restart Horizon so it begins listening to the `campaign-control` queue.

In-app notifications are sent to the campaign creator and the user who scheduled it when sending starts, and when submission processing finishes. The completion notice reports provider acceptance and failures; later delivery feedback can still update the report. `DISPATCH_MAX_CAMPAIGN_RECIPIENTS` sets the platform ceiling (default 65,000); each workspace can set a lower limit in Workspace settings. Live SendGrid campaigns must choose a batch size from the current warm-up options, up to 20,000 recipients. The platform value `DISPATCH_CAMPAIGN_PACING_INTERVAL_HOURS` defaults to seven hours; an owner or administrator can set a different live interval per workspace (1–168 hours). Simulation pacing is independently configurable per workspace in minutes, and is off by default. Each campaign saves its chosen interval when scheduled. Raising a recipient cap or shortening a gap does not increase the provider rate limit or SendGrid warm-up allowance.

## Reporting definitions

Audience at snapshot: contacts matching the selected list/segment when the background snapshot is built, bounded to contacts already created when the campaign was scheduled.
Eligible at snapshot: unique recipient rows actually snapshotted.
Excluded at snapshot: audience minus eligible; includes unknown, archived and suppressed contacts.
Attempts: durable simulated adapter outcomes, including temporary deferrals.
Acceptances: recipient terminal accepted state, not confirmed inbox delivery.
Failures: recipient terminal failed state.
Suppressed before submission: snapshotted recipients subsequently blocked by the eligibility recheck.
Retries: attempts numbered greater than one; routine job replay with no new attempt is not a retry metric.

Historical eligibility counts are snapshot values; current pre-flight counts may differ. Reports expose actual stored data and no invented opens/clicks/revenue.

## Phase 1C

Draft → ready → scheduled → processing → completed remain the primary states. Scheduled/processing campaigns may pause, retain paused_from and resume; cancellation preserves in-flight evidence. SendGrid attempts reserve submitting before HTTP; accepted/sandbox_validated/deferred/rejected/uncertain outcomes persist separately from delivery feedback. Uncertain recipients hold completion pending explicit evidence-based reconciliation. Provider feedback can arrive before acknowledgement and must not trigger replay. Delivery completion is submission work completion, not proof that all receiving servers have accepted mail; late events remain ingestible.

Mode, sender, content, recipient address, privacy flags and unsubscribe base freeze at scheduling. Later configuration cannot transmit prior simulations. Live scheduling requires SEND confirmation plus all pre-flight gates; imports/list changes never restore eligibility. See sendgrid-setup.md for retries, cancellation race limits, throttling and reconciliation. Test preparation creates a distinct one-contact draft and never submits automatically.
# Large audience preparation and queue delivery

Native list and segment campaigns no longer count and materialise the whole audience in the web request. Scheduling stores the immutable campaign content and audience rules, returns immediately, and queues recipient preparation. Horizon scans the audience in bounded batches (default 250 contacts), stores eligible recipient snapshots and updates progress counters. It does not queue delivery until preparation finishes and all safety checks pass. Audience counts and eligibility are checked during this background preparation; a campaign with no eligible contacts or one above the configured recipient/pilot limit is failed before any recipient is submitted.

The campaign owner can choose a send time (or leave it empty to start now), type `SEND` for live delivery, and confirm directly from the final review. There is no separate “Mark ready” step.

The campaign page polls every five seconds while work is active and shows checked, eligible, excluded, waiting and processed counts. The configured system mailer receives a start email when the campaign begins processing and a completion email when all submissions have reached a terminal state. Completion means accepted by the provider or failed/suppressed; SendGrid delivery, bounce, open and click feedback can continue afterward. Email notices go only to verified, current members who created or scheduled the campaign. With `MAIL_MAILER=log`, they are written to the application log instead of being delivered.

Provider submission is controlled separately from queueing. `SENDGRID_REQUESTS_PER_MINUTE` (default 60) and `DISPATCH_SMTP_REQUESTS_PER_MINUTE` (default 30) are enforced immediately before each external request across concurrent workers. A recipient that reaches the provider limit is deferred for a later attempt; Dispatch does not send it early. At 60 per minute, 60,000 live submissions take at least about 16 hours 40 minutes, before retries or provider delays. This is an application setting, not a SendGrid API requirement; set it to the rate approved for the account and sending programme. A paid SendGrid plan's monthly volume allowance is separate. Simulations are queued promptly and then run as fast as the Horizon workers and database can process them; they make no external requests.

Large imports also require adequate `DISPATCH_IMPORT_MAX_ROWS` and `DISPATCH_MAX_CAMPAIGN_RECIPIENTS` values. The defaults are 25,000 imported rows and 65,000 eligible campaign recipients. The upload is still subject to the 5 MB file limit. Raise these values only for the intended environment, then rebuild the Laravel config cache. The server migration must be applied before the queue progress and notification outbox are used.
