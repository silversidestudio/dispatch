# Campaign lifecycle

## States

`draft → ready → scheduled → processing → completed`

Draft/ready/scheduled/processing campaigns may be cancelled. Infrastructure/provider-authorisation failures can result in failed processing. Individual simulated recipient rejections do not make the whole campaign fail: a completed campaign means every snapshotted recipient has a terminal result, not that every recipient was accepted.

Only drafts without a snapshot can be edited. Duplicate creates a new draft with no recipient snapshot or delivery history. A ready campaign can be duplicated to revise it. Illegal transitions are rejected on the server under transactional campaign locks.

## Pre-flight

Required: active company, company postal address, tenant-owned sender identity, non-empty subject/HTML/plain text, sender-address footer placeholder, unsubscribe placeholder in both bodies, a valid tenant-owned list/segment and at least one eligible contact. Campaigns are limited to `DISPATCH_MAX_CAMPAIGN_RECIPIENTS` eligible recipients per send (10,000 by default); this setting does not change provider rate limits or account quotas. Unknown eligibility, suppression and archived contacts are excluded. Simulation remains the default; SendGrid sandbox/live use separate explicit modes and the Phase 1C gates below. A successful simulation never verifies a sender.

## Snapshot and scheduling

Scheduling saves an immutable content, subject, sender identity, reply-to, sender postal address and audience definition, then returns while background work builds the recipient snapshot. The snapshot job scans contacts in bounded ID-ordered batches (`DISPATCH_CAMPAIGN_SNAPSHOT_BATCH_SIZE`, default 250) and stores eligible recipients with their personalised address and fields. Each recipient is unique per campaign/contact. A contact added after scheduling is outside the snapshot; current suppression, eligibility, address and company status are checked again before submission. Snapshot building can resume after a worker interruption.

Once the snapshot is complete, the campaign-control queue reserves recipients in batches (`DISPATCH_CAMPAIGN_ENQUEUE_BATCH_SIZE`, default 1,000) and hands recipient jobs to Horizon's `default` queue. The browser request does not synchronously count or create every recipient, and the campaign page refreshes its progress automatically. The progress panel distinguishes snapshot work, jobs handed to Horizon, remaining queue work, submissions accepted by SendGrid, provider feedback, failures and suppressions. “Handed to Horizon” is cumulative; it does not mean those messages are still waiting in the queue. SendGrid request throttling remains in the delivery adapter and is separate from how quickly jobs are placed on Horizon.

The campaign is green after submission work finishes. For SendGrid campaigns, the page continues to poll while recipient delivery outcomes are arriving, and separates “accepted by SendGrid” from confirmed receiving-server delivery. SendGrid acceptance is not inbox placement. A delayed queue pump starts due campaigns; `dispatch:tick`, scheduled every minute, recovers due work after dispatch loss or worker restart. Cancellation leaves prior attempts/events in history and stops remaining work.

The UI converts a scheduled browser-local time to an ISO timestamp; storage and jobs use UTC. Leave the date empty to initiate simulation immediately. A delayed queue pump starts due campaigns. `dispatch:tick`, scheduled every minute, reconciles due scheduled/processing campaigns after dispatch loss or worker restart. Cancellation leaves prior attempts/events in history and stops remaining work.

## Reporting definitions

Audience at snapshot: contacts matching the selected list/segment at scheduling.
Eligible at snapshot: unique recipient rows actually snapshotted.
Excluded at snapshot: audience minus eligible; includes unknown, archived and suppressed contacts.
Attempts: durable simulated adapter outcomes, including temporary deferrals.
Acceptances: recipient terminal accepted state, not confirmed inbox delivery.
Failures: recipient terminal failed state.
Suppressed before submission: snapshotted recipients subsequently blocked by the eligibility recheck.
Retries: attempts numbered greater than one; routine job replay with no new attempt is not a retry metric.

Historical eligibility counts are snapshot values; current pre-flight counts may differ. Reports expose actual stored data and no invented opens/clicks/revenue.

## Phase 1C

Draft → ready → scheduled → processing → completed remain the primary states. Scheduled/processing campaigns may pause, retain paused_from and resume; cancellation preserves in-flight evidence. SendGrid attempts reserve submitting before HTTP; accepted/sandbox_validated/deferred/rejected/uncertain outcomes persist separately from delivery feedback. Uncertain recipients hold completion pending explicit evidence-based reconciliation. Provider feedback can arrive before acknowledgement and must not trigger replay. Completion records that Dispatch finished submission jobs; SendGrid feedback is tracked separately and can arrive later.

Mode, sender, content, recipient address, privacy flags and unsubscribe base freeze at scheduling. Later configuration cannot transmit prior simulations. Live scheduling requires SEND confirmation plus all pre-flight gates; imports/list changes never restore eligibility. See sendgrid-setup.md for retries, cancellation race limits, throttling and reconciliation. Test preparation creates a distinct one-contact draft and never submits automatically.
