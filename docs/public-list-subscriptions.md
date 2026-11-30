# Public mailing list subscriptions

## Current implementation

Public subscription pages are optional per organisation and per mailing list. Each published list has a separate high-entropy link. A visitor enters an email address and may add their name; Dispatch sends a confirmation email through the application's system mail transport. A browser page asks the visitor to confirm, so email link scanners cannot subscribe someone by opening the link alone. Confirmation links expire after 48 hours.

Confirmation creates or reuses the organisation's contact, adds membership to that one list, and records a list-scoped consent entry. It does not change the contact's organisation-wide eligibility field. Campaign audience checks accept list-scoped consent only for the corresponding list or a segment whose saved rules include that list. Existing global eligibility continues to apply as before. A person may re-subscribe to a specific list after an unsubscribe by completing double opt-in again; the original company-wide suppression record stays in place and the new consent applies only to that list. Hard bounces, complaints and administrative blocks cannot be cleared this way.

Pending, unconfirmed subscription requests are removed after 30 days beyond their 48-hour expiry by the daily `dispatch:prune-subscription-requests` scheduler command. Confirmed records are retained as consent evidence. Contact erasure redacts subscription email and name fields while preserving minimal suppression and audit evidence.

## Setup

1. In Workspace settings, enable hosted subscription pages and optionally add the organisation's privacy notice URL.
2. Open the chosen mailing list and enable its Public subscription page.
3. Add a sign-up page description, or leave it blank to reuse the list description.
4. Copy and share that list's subscription link.
5. Keep the system email transport configured. Confirmation mail uses the platform SMTP/mail transport, not the company's campaign SendGrid credentials.

The company-wide setting is off by default. Disabling it immediately makes all public list links unavailable. Disabling a single list makes only that list's page unavailable.

## Boundaries and next options

The first version provides hosted pages only. It does not provide a JavaScript widget or iframe embed; a hosted link can be used in a website button or QR code in the meantime. A future embed should use an isolated, versioned form endpoint and separate abuse controls rather than exposing campaign APIs or bypassing CSRF protection.

Double opt-in records evidence of the visitor's request and email confirmation. It does not make every campaign lawful by itself; organisations remain responsible for their notices, audience source and applicable marketing rules. Staging configured with `MAIL_MAILER=log` will write the confirmation to application logs rather than deliver it.
