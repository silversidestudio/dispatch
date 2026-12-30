# Campaign alerts and queue summaries

## Recipients and branding

Health-hold alerts go to the campaign creator and scheduler, workspace owners by default, any additional members selected in **Workspace settings → Campaign alert recipients**, and active, verified platform administrators. Owners can change the owner and additional-member preferences. Platform administrators use their profile's alert address for health alerts, falling back to their login email. Alerts use the system mailer and the workspace's email branding. In log or array mode the application records the message without sending it.

The notification bell records mail handoffs for the associated account and refreshes while the page is visible. Mail acceptance does not prove inbox delivery. Campaign notification history shows handoff status. Platform administrators can send a current hold alert from the company’s SendGrid warm-up panel without clearing the hold.

Clearing a health hold offers an unchecked-by-default option to notify the health-alert recipients. Clearing the hold does not resume a paused campaign. Resuming a campaign separately sends a resume notification when no health hold remains.

## Queue summaries

Enable **Queue summary emails** on a campaign draft and enter up to ten addresses. The setting is off by default for new and duplicated campaigns. A run is one released sending group, which can contain several internal batches when automatic growth is enabled.

The scheduler waits 24 hours after it observes that the group's submission work has finished, then captures the recorded results and queues one email per address. The email reports unique recipients for each provider event type. A recipient may appear in more than one event type. Later feedback can still arrive, and generic SMTP may have no delivery feedback configured. Simulation summaries contain simulated results only.

The campaign page shows summary status. Mail failures retry up to five times. A worker interrupted during mail handoff is marked uncertain for investigation to avoid an automatic duplicate. The scheduler must run each minute and Horizon must process the jobs. Review failed or uncertain deliveries before retrying manually.

## Deployment

Run the new database migrations, build frontend assets, refresh cached configuration and restart Horizon through the existing deployment process. Keep the Laravel scheduler running. No changes to campaign delivery credentials or warm-up thresholds are required.
