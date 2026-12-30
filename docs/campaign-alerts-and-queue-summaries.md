# Campaign alerts and queue summaries

## Recipients and branding

Health-hold alerts go to the campaign creator and scheduler, workspace owners by default, any additional members selected in **Workspace settings → Campaign alert recipients**, and active, verified platform administrators. Owners can change the owner and additional-member preferences. Platform administrators use their profile's alert address for health alerts, falling back to their login email. Alerts use the system mailer and the workspace's email branding. In log or array mode the application records the message without sending it.

The notification bell records mail handoffs for the associated account and refreshes while the page is visible. Mail acceptance does not prove inbox delivery. Campaign notification history shows handoff status. Platform administrators can send a current hold alert from the company’s SendGrid warm-up panel without clearing the hold.

Clearing a health hold offers an unchecked-by-default option to notify the health-alert recipients. Clearing the hold does not resume a paused campaign. Resuming a campaign separately sends a resume notification when no health hold remains.

## Sending notifications

On a campaign draft, independently enable a notification when each sending group finishes submission, a daily summary, or both. Both are off by default for new and duplicated campaigns. Enter up to ten email addresses. A group may contain several internal batches.

Group alerts are queued when the scheduler observes that submission work has finished. Provider feedback can arrive later. Daily summaries combine opted-in groups completed on the same UTC date for each workspace and address. They are prepared at 09:00 UTC the following day using feedback recorded at that time. Events can appear in more than one category. Delivered means accepted by the receiving server. Simulation activity never represents external delivery.

Existing delayed summaries retain their original 24-hour behaviour. Existing campaign email settings are carried forward as daily summaries. Mail failures retry up to five times. An interrupted mail handoff is marked uncertain for investigation to avoid automatic duplicates. The scheduler must run each minute and Horizon must process the jobs.

## Deployment

Run the new database migrations, build frontend assets, refresh cached configuration and restart Horizon through the existing deployment process. Keep the Laravel scheduler running. No changes to campaign delivery credentials or warm-up thresholds are required.
