# Resend Email Logs Design

## Status

Draft for review.

## Intent

Give Hype Event Hub admins one place to search email activity for messages sent by the application through Resend. The page should match the supplied filter-bar reference: recipient search, a date-range selector defaulting to **Last 15 days**, and a status selector defaulting to **All Statuses**.

The log covers Hype Event Hub emails sent through Resend, including registration QR confirmations, QR resend requests, CSV-import confirmations, event invitations, and account emails such as password-reset notifications. It does not expose Resend account-wide mail from unrelated applications.

## Goals

- Add a responsive, admin-only **Email Logs** page and sidebar item.
- Show recipient, email type/subject, current delivery status, and sent/last-updated time in a paginated table.
- Search recipient email and filter by date range and Resend/application status.
- Use the Resend API to backfill available historical Hype Event Hub messages.
- Use signed Resend webhooks to update statuses as delivery events arrive.
- Record all new Hype Event Hub mail in the local database so the admin page does not call Resend on every search. Explicitly tracked registration/invitation mail also records queue failures; successful Resend messages without an explicit tracking row (such as password reset notifications) are added by the Laravel sent-message listener.
- Store only email metadata needed for support and filtering; never store message HTML, text, QR data, registration codes, or attachments.

## Non-goals

- A general Resend account dashboard or log for other applications using the same Resend account.
- Displaying message bodies, attachments, or registration secrets.
- Sending, retrying, or editing an email from the log page.
- Replacing the existing event invitation history UI.

## Approaches

1. **Local app log with Resend backfill and webhook updates (selected):** import the app's identifiable historical Resend metadata, record new application messages locally, and update their statuses from verified Resend webhooks. Search and filters query the local database.
2. **Call Resend for every page/search request:** this exposes provider credentials to a server integration on each request, makes search slow, and requires walking Resend's cursor pages because its sent-email list supports cursor pagination rather than recipient/date/status filters.
3. **Local send records only:** this misses provider delivery outcomes and cannot backfill prior messages.

## UX and behavior

1. Add **Email Logs** to the Admin sidebar and route access rules. Scanner users and unauthenticated visitors cannot open the page or its API.
2. Place a filter row above the table with:
   - Search input for a recipient email.
   - Date range selector, default **Last 15 days**. Include useful presets and an all-time option.
   - Status selector, default **All Statuses**.
3. Show newest activity first. Paginate server-side so large log histories stay responsive. Reset to page one when a search/filter changes.
4. Show clear loading, empty, and error states. Keep the layout responsive and consistent with the current orange/cream dashboard.
5. Display known statuses using readable labels: Queued, Sent, Delivered, Delayed, Bounced, Complained, Opened, Clicked, Suppressed, and Failed. Unknown provider events remain visible as a safe fallback rather than breaking the log.
6. A **Delivered** status means the recipient mail server accepted the message; it does not promise placement in the inbox.

## Data and API design

- Add a unified `outbound_email_logs` table. One row represents one application email to one recipient and stores a local tracking ID, nullable Resend email ID, nullable event ID, recipient, subject, type, current status, queued/sent/last-event timestamps, and standard timestamps. Add indexes for the Resend ID, recipient/date search, event, and status/date filters.
- Add a small `resend_webhook_events` table with a unique provider event ID, Resend email ID, nullable email-log reference, event type, and occurrence time. Store only these fields for deduplication/reconciliation; do not persist the full webhook payload.
- Keep the existing `email_invitations` table and per-event invitation history intact. New invitation sends also create a unified email-log row.
- Create a server-side paginated Admin endpoint accepting `search`, `period`, `status`, and `page` parameters. The endpoint reads only the local log table and requires the existing authenticated Admin role.
- Use Laravel's existing `RESEND_API_KEY` configuration for a resumable, idempotent Artisan backfill command. Follow Resend's cursor pagination and upsert by provider email ID. Import only messages matching the exact configured Hype Event Hub sender and known app mail subject patterns (registration confirmation, event invitation, and password reset notification); do not import every message in a shared Resend account. If another application shares the same sender and uses one of those exact subjects, Resend's list metadata cannot prove which app sent it, so historical app-only classification is best-effort; skip any record that cannot be confidently classified. New sends are captured from Laravel's Resend sent-message event and associated by Resend ID.
- Backfilled rows get available provider metadata and `last_event` status. New locally recorded rows also retain their app email type and event association.
- Before queueing/sending an app email, create the local row with `queued` status and attach its local tracking ID to the mailable. If queue dispatch itself throws, immediately mark that row `failed`. Laravel's `MessageSent` event reads the Resend transport's `X-Resend-Email-ID` header and marks the row `sent`. Synchronous send failures and exhausted queue failures mark the row `failed` without recording the message body or raw exception text.
- Add a public Resend webhook endpoint outside Sanctum authentication. Verify the signature against the raw request body using `RESEND_WEBHOOK_SECRET`, reject invalid signatures, deduplicate by Resend's event ID, and update the matching row by Resend email ID. For a known Hype subject, retain a verified unmatched event for race-safe reconciliation; for other subjects, retain an event only if its Resend ID already matches a locally recorded Hype email. Subscribe to the email lifecycle events supported by Resend, including sent, delivered, delayed, bounced, complained, opened, clicked, failed, and suppressed.
- Add `RESEND_WEBHOOK_SECRET` to deployment configuration instructions. The existing API key remains server-side and is never returned to the browser.

## Status and consistency rules

- `queued` is created when Laravel accepts the local queue/send operation.
- `sent` means Resend accepted the message for processing.
- Verified webhooks advance the current status and add a minimal event record. Duplicate webhook deliveries are harmless. Compare each event's provider timestamp with the row's last-event timestamp and ignore older status updates that arrive after newer events.
- A repeated backfill is safe: it updates matching provider records instead of creating duplicates.
- If a webhook arrives before a locally recorded message has its Resend ID attached, retain the verified event receipt keyed by Resend email ID without creating an email-log row. When a matching locally tracked or backfilled Hype Event Hub row appears, attach and replay its pending events in timestamp order. Unmatched provider events stay out of the Hype Event Hub log.
- Keep status timestamps in UTC and format them in the dashboard's local display timezone.

## Security and privacy

- Admin authentication and role checks apply to both page data and export/debug paths; this feature does not add a public listing endpoint.
- Verify Resend signatures before trusting webhook content. The webhook endpoint is exempt from browser CSRF because it uses provider signature verification, not a user session.
- Never expose `RESEND_API_KEY` or `RESEND_WEBHOOK_SECRET` to Next.js client code.
- Restrict backfill to known app sender/subject patterns. Do not pull all account messages into Hype Event Hub.
- Keep recipient email because it is required for search and support, but do not save email content, QR material, registration codes, attachment bytes, or unfiltered provider payloads.

## Rollout

1. Add schema, local mail tracking, Admin listing API, and the email-log page.
2. Configure the Resend webhook to the production API endpoint and subscribe to the supported email lifecycle events. Add the webhook signing secret to the API environment, then clear Laravel's cached config during deployment.
3. Run the idempotent backfill command to import the historical messages Resend still exposes.
4. Confirm new sends appear as queued/sent and webhooks advance delivery status. Check that filters stay app-only and that the Resend key is never present in browser requests.

## Acceptance criteria

1. Admins can open Email Logs from the sidebar; Scanner users cannot see or access it.
2. Admins can search recipient email and filter by date and status, with Last 15 days and All Statuses as the defaults.
3. The table is paginated, newest activity first, and remains usable on narrow screens.
4. Existing and new Hype Event Hub registration QR, invitation, and account emails appear, while unrelated Resend-account emails do not. Historical import uses strict sender and known-subject matching; if that identity is ambiguous because another app shares both, ambiguous history is skipped. New Laravel Resend messages are scoped by their provider IDs and local send event.
5. Resend API backfill is cursor-paginated and idempotent.
6. Verified webhook events update the corresponding email row, duplicate events do not create duplicate history, and older events cannot overwrite a newer status.
7. Queue dispatch, synchronous send, and exhausted worker failures appear as Failed; successful API acceptance appears as Sent until a later provider event updates it.
8. Recipient, subject/type, status, and timestamps are available; message bodies, QR content, registration codes, and attachments are not stored or returned.
9. Resend credentials remain server-only.

## References

- Resend [List Sent Emails endpoint](https://resend.com/changelog/list-sent-emails-endpoint) documents cursor pagination and the sent-email metadata available for backfill.
- Resend [Webhook verification guidance](https://resend.com/changelog/managing-webhooks-via-api) requires signature verification against the raw request body.
- Resend [Webhook event visibility](https://resend.com/changelog/webhook-event-visibility) documents recipient-specific delivery events and event metadata.
