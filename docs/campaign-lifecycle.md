# Campaign lifecycle

## States

`draft → ready → scheduled → processing → completed`

Draft/ready/scheduled/processing campaigns may be cancelled. Infrastructure/provider-authorisation failures can result in failed processing. Individual simulated recipient rejections do not make the whole campaign fail: a completed campaign means every snapshotted recipient has a terminal result, not that every recipient was accepted.

Only drafts without a snapshot can be edited. Duplicate creates a new draft with no recipient snapshot or delivery history. A ready campaign can be duplicated to revise it. Illegal transitions are rejected on the server under transactional campaign locks.

## Pre-flight

Required: active company, company postal address, tenant-owned sender identity, non-empty subject/HTML/plain text, sender-address footer placeholder, unsubscribe placeholder in both bodies, a valid tenant-owned list/segment and at least one eligible contact. The campaign recipient cap defaults to 10,000 and is configurable. Unknown eligibility, suppression and archived contacts are excluded. Simulation remains the default; SendGrid sandbox/live use separate explicit modes and the Phase 1C gates below. A successful simulation never verifies a sender.

## Snapshot and scheduling

Scheduling saves an immutable copy of the content, sender details, reply-to, postal address and audience rules, then hands recipient preparation to the background queue. A contact-ID ceiling prevents contacts created after scheduling from entering the snapshot. The worker creates unique campaign/contact rows and queued events in resumable batches, with a saved cursor; sending waits for the snapshot to finish. Once created, each recipient keeps the exact address and personalisation selected for that campaign. The pre-submission checks still enforce current eligibility and suppression. As with any asynchronous snapshot, changes to list membership or eligibility while a large snapshot is still being built may affect contacts not yet processed; once preparation finishes, later list changes cannot add recipients.

The UI converts a scheduled browser-local time to an ISO timestamp; storage and jobs use UTC. Leave the date empty to initiate the selected delivery mode immediately. Scheduling records the campaign content and audience rules, then queues recipient snapshot creation in the background. Recipient records are built in resumable batches; sending cannot start until that snapshot is complete. The campaign page shows snapshot progress.

When due, `dispatch:tick` moves the campaign into processing and queues a bounded number of recipient jobs. `DISPATCH_CAMPAIGN_DISPATCH_BATCH_SIZE` caps each campaign's queued batch, while `DISPATCH_CAMPAIGN_MAX_JOBS_PER_TICK` caps fan-out per pump run. Live provider submissions are separately throttled by `SENDGRID_REQUESTS_PER_MINUTE` or `DISPATCH_SMTP_REQUESTS_PER_MINUTE`; provider limits are enforced immediately before each submission across concurrent workers. The scheduler runs `dispatch:tick` every minute and recovers work after worker or scheduler restarts. Cancellation leaves prior attempts/events in history and stops remaining work.

In-app notifications are sent to the campaign creator and the user who scheduled it when sending starts, and when submission processing finishes. The completion notice reports provider acceptance and failures; later delivery feedback can still update the report. For large audiences, the campaign recipient cap can be configured with `DISPATCH_MAX_CAMPAIGN_RECIPIENTS` (default 10,000). Raising this cap does not increase the provider rate limit.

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
