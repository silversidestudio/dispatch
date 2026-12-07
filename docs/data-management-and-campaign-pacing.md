# Data management and paced campaigns

## Contact search and exports

- Contacts can be searched across the organisation by email, first name, last name or company name. The active, archived and recently deleted views remain separate.
- Mailing-list search covers the same fields. “In this list” is limited to current members; “All contacts” remains organisation-wide.
- Owners, administrators and campaign managers can export selected contacts or all contacts matching the current filters. List exports are limited to that list. Suppressed-address search and export are organisation-wide.
- CSV files are streamed in bounded database chunks and spreadsheet formula prefixes are neutralised.
- Export permissions are checked on the server. Every query is scoped to the selected organisation.

## Removing a contact from a list

“Delete from list” removes only the mailing-list membership. It does not delete the contact record, remove their membership in another list, or change consent and suppression history. The global Contacts area retains its existing soft-delete and restore workflow.

## Re-subscription after an unsubscribe

The contact detail page offers “Record a new subscription” only when the organisation-wide suppression reason is `unsubscribed`. The operator must choose an active list, record how and why the person asked to subscribe again, and confirm the request is new.

After a genuine new request is recorded, Dispatch clears its active unsubscribe block and records the old suppression details in the audit log. The new consent applies only to the chosen list; contacts remain ineligible for other lists unless they have separate consent there. This tool cannot undo hard bounces, complaints, objections or administrative blocks. A provider may also keep its own suppression record, which Dispatch does not remove. The operator must have a genuine new request; clicking the control by itself does not create permission.

## Live campaign batches

The campaign editor offers live SendGrid batch sizes of 50, 100, 250, 500, 1,000, 2,500, 5,000, 7,500, 10,000 or 20,000 recipients. SendGrid campaigns must select a batch size. By default, the full eligible audience is sent in batches: the first batch is released after campaign preparation, then each later batch waits for the configured platform interval after the previous batch finishes submitting or reaches terminal local outcomes. The interval defaults to seven hours and is set with `DISPATCH_CAMPAIGN_PACING_INTERVAL_HOURS`; clients cannot change it. Each campaign stores its interval when scheduled. Simulation is never delayed.

**Send one group only** changes this to one batch total, then stops. The campaign screen offers **Send to remaining people** to prepare another draft against the same audience. That next snapshot excludes recipients already accepted by a live provider, whose submission is uncertain, or who remain in another active wave. The campaign series uses the same content and audience by default; the user reviews and schedules each follow-up explicitly. Follow-up waves cannot be scheduled while another wave is active or until the platform interval has elapsed since the previous accepted or uncertain live submissions. The daily SendGrid warm-up budget still applies across all campaigns.

The workspace owner or administrator can set a lower maximum campaign audience in Workspace settings. The deployment value `DISPATCH_MAX_CAMPAIGN_RECIPIENTS` is the platform ceiling (default 65,000); no workspace can raise its limit above it. The limit and interval are stored in each scheduled campaign snapshot, so later settings changes affect new campaigns only.

Recipient snapshots and BI pacing preparation run in background jobs. Recipient batches are assigned durably and idempotently. Horizon receives jobs only for the active batch; the existing provider rate limiter, eligibility checks, suppression checks, account readiness checks and retry handling still apply to every recipient. A paused, cancelled or failed campaign does not release later batches.

This setting controls the Dispatch release schedule. It does not override a delivery provider’s account status, plan limits, rate limits, acceptance policies or sending restrictions. An administrator must not use it to resume sending through a provider that has suspended or closed an account.

## Verification

The feature tests cover tenant-scoped contact and suppression exports, filtered search, safe CSV values, list-only removal, restricted re-subscription, snapshot wave assignment, and seven-hour queue release timing. See `tests/Feature/ContactsTest.php` and `tests/Feature/CampaignDeliveryTest.php`.
# Large-list campaign waves

Campaigns can be sent in waves without splitting the underlying mailing list. A live campaign keeps an immutable recipient snapshot. **Send one group only** sends up to the selected group size and then stops. The **Send to remaining people** action creates a follow-up draft from that completed, cancelled or failed live campaign and retains the same audience and campaign series.

When the follow-up snapshot is built, Dispatch skips contacts already accepted by a live provider, whose submission result is uncertain, or still pending in another active wave. Simulations and SendGrid sandbox checks do not count as live submissions. The follow-up audience preview reports how many contacts are eligible, already sent in an earlier wave, or otherwise excluded. The operator still reviews and explicitly schedules each wave.

The per-wave size and interval remain subject to the platform's SendGrid warm-up policy and provider rate controls. Follow-up waves cannot be scheduled until the configured interval after the previous live submissions, and the account's daily warm-up allowance is shared across all campaigns. Releasing a wave to Horizon does not bypass those limits. The term “sent” in this workflow means submitted or potentially submitted to a live provider; it does not mean confirmed inbox placement. Provider acceptance, delivery, bounce, complaint and unsubscribe results remain visible in each wave's own report.

Use **Duplicate** to continue the same campaign series; its earlier live recipients are skipped automatically. Use **Send to remaining people** for the guided next-group action. Create a new campaign when you intentionally want to start a separate series with a fresh audience.
