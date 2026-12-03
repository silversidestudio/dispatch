# Dispatch ↔ Business Intelligence integration

## State and contract boundary

Dispatch contains a disabled-by-default BI adapter. The BI Gitea repository was fetched read-only at `codex/dispatch-api-contract`, commit `ed8812b`; only the published suppression contract below is considered fixed. List, snapshot, eligibility, delivery-feedback and change-feed paths and payload shapes remain provisional Dispatch-side fixture mappings until BI publishes those contracts. Do not enable those calls against a real BI service yet.

The suppression contract is verified against BI OpenAPI at commit `ed8812b`: `POST /api/v1/suppressions`, payload `event_id` (UUID), `email`, `type` (`unsubscribe`, `objection`, or `complaint`), and `occurred_at` as an ISO 8601 timestamp with timezone and seconds. Dispatch sends UTC values such as `2026-11-30T12:30:00Z`. The BI API requires the configured main Dispatch API client and the `suppressions:write` grant. HTTP 204 acknowledges; HTTP 409 is retained as a conflict for investigation. Dispatch stores the full payload encrypted and retries with the same event UUID and payload.

## Ownership and safety

BI remains the master for businesses, contacts, lists and marketing eligibility. Dispatch stores only an immutable campaign recipient snapshot and BI identifiers; BI imports do not create rows in Dispatch's contact book. Dispatch retains campaign and delivery history plus an organisation-scoped suppression that blocks immediately. A suppression is checked when importing and again immediately before every submission.

BI is off by default. Enabling it requires both the installation settings and the Platform Admin switch: `DISPATCH_BI_ENABLED=true`, a HTTPS BI URL, a scoped bearer token, and the internal organisation ID in `DISPATCH_BI_ORGANISATION_IDS`. After that configuration is present, a Platform Super Administrator must enable BI under Platform administration. The switch is stored in the `platform_features` table and defaults to disabled; its migration is included with this release. The BI-side API client must be the configured main Dispatch client and have `suppressions:write`; do not use a client-installation token. Every screen/action/job/feedback request is checked server-side. Platform status alone does not bypass the organisation allowlist. Client organisations outside the allowlist continue using normal Dispatch audiences and delivery.

The bearer token is read only by the server-side API client. Request and response bodies, email addresses, bearer credentials and raw payloads are not written to logs. Outbound event payloads are encrypted at rest in Dispatch's transactional outboxes.

## Dispatch-side fixture adapter contract

Configure endpoint paths from the BI OpenAPI once available. Paths must be relative and may use `{list}` as an encoded path value.

- `GET {lists_path}?status=approved&limit=100` → `{ "data": [{"id":"…","name":"…","description":"…","count":0,"approved":true}] }`. Dispatch shows only `approved: true` entries.
- `GET {list_snapshot_path}?cursor=…&limit=200` → `{ "data": [{"contact_id":"…","business_id":"…","email":"…","first_name":"…","last_name":"…"}], "next_cursor":"…" }`. `next_cursor: null` ends the import. Each committed page advances the cursor in the same transaction as the recipient rows. A retry replays that page idempotently.
- `POST {eligibility_path}` with `{ "recipients": [{"contact_id":"…","email":"exact imported address"}] }` → `{ "decisions": [{"contact_id":"…","email":"exact imported address","approved":true,"expires_at":"…"}] }`. Requests are bounded to 100. Missing, mismatched, expired, denied and unavailable decisions all hold a recipient. Expired decisions are rechecked before queueing. Dispatch also checks its local suppression at queueing and directly before provider submission.
- `POST {delivery_feedback_path}` is currently a fixture adapter. Dispatch creates a stable UUID, encrypted outbox row and retry schedule for each mapped delivery event. Only 204 is accepted as acknowledgement; 409 is visible as a conflict.
- `POST /api/v1/suppressions` uses the contract above. Local unsubscribes, objections and complaints are applied immediately; authorized internal-organisation events are placed in the encrypted retry outbox in the same database transaction. This feedback is independent of whether a campaign audience came from BI or native Dispatch lists.
- `GET {changes_path}?cursor=…&limit=200` → `{ "data": [{"change_id":"…","contact_id":"…","type":"withdrawal|suppression|address_changed","email":"the exact imported address"}], "next_cursor":"…" }`. Each page's local changes and next cursor commit atomically. Address changes hold the old snapshot; they do not rewrite historical recipient data. A new campaign/import is needed to use a changed address.

Still unpublished: approved-list browsing and recipient snapshot endpoints; pre-send eligibility request and approval expiry semantics; delivery feedback endpoint/schema; change-feed endpoint/schema and cursor semantics. These paths currently use Dispatch-owned fixtures and must not be connected to BI until their contracts are published and reconciled.

## Operational view

The campaign page shows the selected BI list import state, page/recipient totals, duplicate-address skips, eligibility check state, held recipients, pending/conflict feedback counts and last successful change-feed sync. Recipient addresses are not shown in this BI status panel. Conflict rows are retained for investigation rather than silently retried.

The scheduled commands `dispatch:bi-sync` and `dispatch:bi-feedback-retry` do nothing for unauthorised organisations. Both are inert while BI is disabled. Queue workers also check the feature/organisation gate before calling BI.

## Verification

Fixtures live in `tests/Fixtures/bi/`. Tests must cover disabled feature, organisation isolation, paginated/resumable import, no local master-contact creation, local suppression, exact-address approval, expiry, API outage, 204 acknowledgement, 409 conflict, duplicate feedback, change cursor atomicity and suppression at pre-send time. Tests use fake HTTP responses only. Live sending stays disabled while verifying the integration.
