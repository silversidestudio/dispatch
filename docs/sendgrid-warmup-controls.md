# SendGrid sending ramp

Dispatch applies an automatic, company-wide daily ceiling to live SendGrid submissions. The company user sees the current stage and may choose only a campaign batch size that fits it. The limit is checked and reserved in the database immediately before each provider request, so concurrent campaigns, retries and worker restarts cannot bypass it.

## Why the ramp exists

SendGrid advises senders to keep lists current, send only to people who opted in, remove invalid/bounced/unsubscribed addresses, and increase volume gradually instead of making a sudden large jump. SendGrid does **not** publish one universal numeric warm-up schedule for all accounts.

SendGrid Trial and Essentials accounts use shared IP pools that SendGrid manages and adjusts using engagement, bounce and complaint signals. A Dispatch daily cap is therefore an account-level volume ramp; it is not SendGrid's shared-IP warm-up mechanism. Dedicated IPs require a separate IP warm-up in SendGrid. Dispatch requires a platform administrator to confirm that this native warm-up is configured before permitting live sending from a dedicated-IP account.

Sources:

- [SendGrid: Best practice for sending bulk emails to avoid flags](https://help.twilio.com/articles/51618711228443)
- [SendGrid: Shared IP Pools 101](https://help.twilio.com/articles/47620988309915)
- [SendGrid: Best practices for automated IP warm-up](https://help.twilio.com/articles/47394780268699)
- [SendGrid: Steps after getting a dedicated IP address](https://help.twilio.com/articles/47450566018971)

## Default Dispatch progression

The initial Dispatch policy is deliberately gradual and editable in the deployment environment. The ramp clock starts on the first real SendGrid submission attempt, so an account with no campaign activity stays at the first stage even if its SendGrid account is old.

| Ramp day | Maximum live submissions per UTC day |
| --- | ---: |
| 1–7 | 50 |
| 8–14 | 100 |
| 15–21 | 250 |
| 22–28 | 500 |
| 29–35 | 1,000 |
| 36–42 | 2,500 |
| 43–49 | 5,000 |
| 50–56 | 7,500 |
| 57 onward | 10,000 |

These numbers are **Dispatch's conservative starting policy**, not a schedule prescribed or guaranteed by SendGrid. The platform-wide ceiling is 20,000/day by default, so an administrator must deliberately change that ceiling and the progression before Dispatch will allow more. Changing the schedule affects every organisation on that installation; campaign users cannot change it.

The ramp is based on time since the first live submission attempt. It does not mean that Dispatch can inspect SendGrid's private sender-reputation score or prove a domain/IP is "warm." Pausing stops live sends and freezes the ramp clock; paused time does not unlock a later stage. A rejected SendGrid authentication or account-status request also pauses the company ramp for administrator review. A platform administrator should pause sending if SendGrid warns, defers rise sharply, complaints appear, or list quality is uncertain. The campaign-level daily guard remains in force during this review.

## Account setup

Open **Platform administration → Companies → company → SendGrid warm-up**.

1. Confirm whether the account uses a **shared IP pool** or a **dedicated IP**. Trial and Essentials normally use shared pools; check the SendGrid account if the plan or IP assignment is unclear.
2. Optionally record when the SendGrid account became active. This is informational only; it does not skip the ramp.
3. For an account with an established sending history, set **Ramp started on** only after reviewing the account's real SendGrid activity and confirming that volume has been increased gradually. Leave it blank for a new, suspended, reinstated or uncertain account. The first live attempt starts at 50/day.
4. For a dedicated IP, enable/confirm SendGrid's own IP warm-up before checking the confirmation in Dispatch.
5. Use **Pause live SendGrid sending** if the provider raises a concern or the business needs to stop the ramp. While paused, campaigns hold without sending and the ramp clock is frozen. Clear the pause only after reviewing the issue.

The settings are platform-admin-only and audited. Backdating the ramp can immediately unlock a later stage, so do not do this based only on the account creation date. For a shared IP account, SendGrid's pool is managed by SendGrid; keep the Dispatch ramp in place because domain/account history and sudden-volume risk still matter.

## Runtime behaviour

- The editor shows the automatic stage, today's used/remaining allowance, and only batch choices at or below the current daily cap.
- The initial stage remains 50/day until the first real SendGrid submission attempt. Later stages become available on the configured ramp days.
- The daily allowance is shared across all live SendGrid campaigns in the organisation and resets at 00:00 UTC.
- A durable reservation is recorded before calling SendGrid. Accepted, rejected, rate-limited, timed-out and uncertain attempts keep their reservation; this avoids exceeding the daily cap if a request may have reached SendGrid.
- Existing SendGrid submissions already recorded for that UTC day are counted when the budget row is first created.
- When the daily allowance is used, remaining recipients wait until the next UTC day. A campaign with a batch size above a newly lowered stage is held for review.
- SendGrid's account limits, service protections, API throttling and provider-side delivery deferrals remain additional controls. This ramp does not guarantee inbox placement or prevent SendGrid from reviewing an account.
- Simulation, SendGrid sandbox validation, and SMTP do not consume this SendGrid allowance.

## Configuration

`DISPATCH_SENDGRID_WARMUP_STAGES` is a comma-separated list of `ramp-day:daily-cap` values. The first stage should start at day `0`. Example:

```ini
DISPATCH_SENDGRID_WARMUP_STAGES=0:50,7:100,14:250,21:500,28:1000,35:2500,42:5000,49:7500,56:10000
DISPATCH_SENDGRID_WARMUP_MAX_DAILY_LIMIT=20000
```

`DISPATCH_SENDGRID_WARMUP_MAX_DAILY_LIMIT` is an additional hard ceiling. A schedule stage cannot exceed it. After changing either setting, rebuild Laravel's cached configuration and restart Horizon so web requests and workers use the same schedule.

## Operational guidance

Before raising the Dispatch ceiling, confirm the SendGrid account is active and review recent processed/delivered/deferred/bounce/complaint activity, audience source and opt-in, and expected volume. SendGrid's own docs recommend gradually increasing volume and using a controlled audience that is likely to engage; they do not say that a certain account age or a particular count guarantees readiness. If a large established list is waiting, ask SendGrid support about the account's permitted volume and warm-up plan instead of backdating the Dispatch ramp to bypass it.
