# SendGrid warm-up and health controls

Dispatch limits live SendGrid submissions per organisation. The default progression is a local policy, not a SendGrid-approved schedule or a guarantee of deliverability. SendGrid manages shared IP pools. Dedicated IPs also require the provider's own warm-up configuration.

## Default progression

| Earliest day | Daily maximum |
|---|---:|
| 1 | 50 |
| 8 | 100 |
| 15 | 250 |
| 22 | 500 |
| 29 | 1,000 |
| 39 | 2,000 |
| 50 | 3,000 |
| 61 | 5,000 |
| 73 | 7,500 |
| 85 | 10,000 |

Each stage must run for at least the interval between the listed days. The scheduled health review advances one stage at a time when the recent feedback is healthy. Delays, pauses and insufficient evidence can extend the schedule beyond 85 days. Automatic campaign batches use the current approved stage. The separate campaign interval, provider rate limit and UTC daily reservation budget still apply.

## Health review

The scheduler runs `dispatch:review-sendgrid-health` every five minutes. It reads authenticated live SendGrid webhook events for the organisation over the most recent seven days. Each metric counts unique campaign recipients in the window. The denominator for rates is unique recipients with relevant feedback. A recipient can appear in more than one metric. Bounces exclude explicitly identified 5.4.1 access-denied rejections. Blocked includes blocked and dropped events, excluding classified shared-IP reputation blocks on shared-IP accounts.

An increase requires at least 50 delivered recipients and feedback on at least three UTC dates in the window. A missing or sparse feed keeps the current stage. Complaints above 0.1% trigger a hold even with a small sample. For bounces above 2%, deferrals above 5%, or blocked/dropped above 2%, a sample of 20–99 recipients produces a warning unless the rate reaches 10% for bounces/blocks or 25% for deferrals. At 100 observed recipients the threshold triggers a hold. The sample minimum is configurable. Explicit 5.4.1 access-denied events warn above the blocked threshold; at 100 observed recipients they hold at 10% or more, or above 5% across at least two feedback dates. Classified shared-IP reputation blocks warn and prevent growth when elevated. Warnings keep the current stage. These are local policy thresholds, not SendGrid requirements.

An unhealthy result holds live SendGrid sending across the organisation. The hold persists even if later feedback improves. A platform administrator can review **Platform administration → Companies → company → SendGrid warm-up**, record a review note and clear the hold once current feedback is no longer unhealthy. The stage waiting period restarts on clearance. Review and resume any campaigns paused by the guard. A stale health check over 15 minutes old also blocks live sending after the initial grace period. Check the Laravel scheduler and webhook delivery if this occurs.

## Configuration

```ini
DISPATCH_SENDGRID_WARMUP_STAGES=0:50,7:100,14:250,21:500,28:1000,38:2000,49:3000,60:5000,72:7500,84:10000
DISPATCH_SENDGRID_WARMUP_MAX_DAILY_LIMIT=20000
DISPATCH_SENDGRID_HEALTH_WINDOW_DAYS=7
DISPATCH_SENDGRID_HEALTH_MIN_RECIPIENTS=50
DISPATCH_SENDGRID_HEALTH_MIN_ACTIVE_DAYS=3
DISPATCH_SENDGRID_HEALTH_HOLD_MIN_RECIPIENTS=100
DISPATCH_SENDGRID_HEALTH_RECIPIENT_ACCESS_PERCENT=5
DISPATCH_SENDGRID_HEALTH_BOUNCE_PERCENT=2
DISPATCH_SENDGRID_HEALTH_COMPLAINT_PERCENT=0.1
DISPATCH_SENDGRID_HEALTH_DEFERRED_PERCENT=5
DISPATCH_SENDGRID_HEALTH_BLOCKED_PERCENT=2
```

Stage keys are zero-based day offsets and values are daily limits. Changing the stage list affects all organisations on the installation and can change the meaning of saved stage indexes. Review the existing stages before changing this setting. Rebuild cached configuration and restart Horizon after environment changes.

## Deployment impact

The migration initialises existing organisations at stage one. Existing campaigns with larger fixed batches can pause until reviewed and rescheduled with an approved size. Existing warm-up start dates do not bypass the new stage gates. Check live campaigns, feedback and the scheduler before deployment. Existing installations with an explicit `DISPATCH_SENDGRID_WARMUP_STAGES` value retain that value until an administrator updates it.

Confirm the SendGrid account is active, sender authentication is valid, webhooks are arriving and the audience is opted in. Review recent delivery, bounce and complaint results before increasing volume. A healthy local gate cannot guarantee inbox placement or prevent a provider review. For dedicated IPs, follow SendGrid's own guidance and confirm its warm-up is configured.

See [SendGrid bulk sending guidance](https://help.twilio.com/articles/51618711228443) and [dedicated IP warm-up](https://www.twilio.com/docs/sendgrid/concepts/reputation/warm-up-ip-addresses).
