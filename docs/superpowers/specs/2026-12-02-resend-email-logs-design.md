# Resend Email Logs Design

## Status

Draft for review.

## Implementation direction update (2026-12-02)

The later user direction selects **live Resend API reads**, not the earlier local-database/backfill design as the Email Logs page's source. The Admin endpoint proxies Resend's List Sent Emails API using the server-side API key, applies app-only sender/subject and UI filters, and returns cursor-paginated metadata. The page refreshes this endpoint every 15 seconds while open. Do not require `resend:backfill-email-logs`, a database import, or webhooks for the page to display the current Resend list. Local audit tables and signed webhooks may remain for separate reconciliation, but they are not the live page data source.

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

1. **Live Resend API read (selected):** the Admin endpoint calls Resend's List Sent Emails API on each page request, keeps the API key on Laravel, filters the response to Hype Event Hub sender/subject patterns, and uses Resend cursor pagination. The page refreshes every 15 seconds while open.
2. **Database snapshot/backfill:** useful for local reporting, but it is not the selected source for the Email Logs page and must not be required to make current Resend messages appear.
3. **Webhook-only display:** can update event state quickly but is not the selected list source; signed webhooks remain optional for maintaining the separate local audit tables.

## UX and behavior

1. Add **Email Logs** to the Admin sidebar and route access rules. Scanner users and unauthenticated visitors cannot open the page or its API.
2. Place a filter row above the table with:
   - Search input for a recipient email.
   - Date range selector, default **Last 15 days**. Include useful presets and an all-time option.
   - Status selector, default **All Statuses**.
3. Show newest activity first. Use Resend's cursor pagination and reset to the first cursor when a search/filter changes. The Resend API does not provide a total count.
4. Show clear loading, empty, and error states. Keep the layout responsive and consistent with the current orange/cream dashboard.
5. Display known Resend statuses using readable labels: Sent, Delivered, Delayed, Bounced, Complained, Opened, Clicked, Suppressed, and Failed. The sent-email list does not represent emails that are still queued.
6. A **Delivered** status means the recipient mail server accepted the message; it does not promise placement in the inbox.

## Data and API design

- Keep `RESEND_API_KEY` in Laravel's existing server-only configuration. The browser calls only `GET /api/email-logs`; Laravel calls Resend's `emails->list()` API and never returns credentials.
- The endpoint accepts recipient `search`, `period`, `status`, and an opaque Resend `after` cursor. Resend supplies up to 100 items per page and no total count. Laravel scans provider pages as needed to fill a 25-row filtered page, stopping at a date boundary or a safe per-request scan cap.
- Keep the app-only scope: exact configured `MAIL_FROM_ADDRESS`, one recipient, and recognized Hype Event Hub subjects (registration QR, event invitation, and password reset). Do not return unrelated messages from the Resend account.
- Apply recipient/date/status filters to current Resend metadata. Derive visible status from Resend's `last_event` and use `created_at` as the sent date. The sent-email list does not represent queued emails, so do not offer a Queued filter.
- The existing `outbound_email_logs` and `resend_webhook_events` tables, send listener, backfill command, and signed webhook may remain for local audit/reconciliation. They are not required by this page and do not populate its live view.
- Do not return message bodies, attachments, QR data, registration codes, raw webhook payloads, or provider secrets.

## Status and consistency rules

- The table reflects Resend's latest `last_event` each time the live list endpoint is requested; the page does not wait for database import or webhook processing.
- The page refreshes every 15 seconds while open and revalidates on focus/reconnect.
- Use Resend cursor pages for navigation. If the per-request scan cap is reached while filters are active, continue from the returned cursor.
- Keep status timestamps in UTC and format them in the dashboard's local display timezone.

## Security and privacy

- Admin authentication and role checks apply to both page data and export/debug paths; this feature does not add a public listing endpoint.
- If the optional webhook is enabled, verify Resend signatures before trusting webhook content. The webhook endpoint is exempt from browser CSRF because it uses provider signature verification, not a user session.
- Never expose `RESEND_API_KEY` or `RESEND_WEBHOOK_SECRET` to Next.js client code.
- Restrict the live list to known app sender/subject patterns. Do not expose all account messages in Hype Event Hub.
- Keep recipient email because it is required for search and support, but do not save email content, QR material, registration codes, attachment bytes, or unfiltered provider payloads.

## Rollout

1. Set `RESEND_API_KEY`, `MAIL_MAILER=resend`, and the verified `MAIL_FROM_ADDRESS` in the deployed Laravel API environment.
2. Deploy the Admin API proxy and Email Logs page; clear Laravel's config cache after changing environment values.
3. Open Email Logs as an Admin and confirm it fetches live Resend data, applies app-only filters, and advances through provider cursors.
4. Configure the signed webhook only if local audit-table reconciliation is also wanted. No backfill command is needed to display the live page.

## Acceptance criteria

1. Admins can open Email Logs from the sidebar; Scanner users cannot see or access it.
2. Admins can search recipient email and filter by date and status, with Last 15 days and All Statuses as the defaults.
3. The table is paginated, newest activity first, and remains usable on narrow screens.
4. Hype Event Hub registration QR, invitation, and account emails appear from the live Resend list, while unrelated Resend-account emails do not.
5. Recipient, date, and status filters work across Resend cursor pages; pagination does not claim a total count Resend does not provide.
6. The page refreshes to show provider status changes without running a backfill command.
7. Recipient, subject/type, status, and timestamps are available; message bodies, QR content, registration codes, and attachments are not returned.
8. Resend credentials remain server-only.

## References

- Resend [List Sent Emails endpoint](https://resend.com/changelog/list-sent-emails-endpoint) documents cursor pagination and the sent-email metadata available for backfill.
- Resend [Webhook verification guidance](https://resend.com/changelog/managing-webhooks-via-api) requires signature verification against the raw request body.
- Resend [Webhook event visibility](https://resend.com/changelog/webhook-event-visibility) documents recipient-specific delivery events and event metadata.
