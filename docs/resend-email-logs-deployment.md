# Live Resend Email Logs Deployment

The Admin Email Logs page reads the current sent-email metadata from Resend's List Sent Emails API through the Laravel API. It does not need the backfill command to populate the page. Laravel keeps the Resend API key server-side and filters the account list to the configured sender and Hype Event Hub subject types.

## Laravel Cloud configuration

Set these values on the Laravel API environment:

```dotenv
RESEND_API_KEY=re_...
MAIL_MAILER=resend
MAIL_FROM_ADDRESS=events@hypeeventhub.com
```

Use the actual verified sender configured for Hype Event Hub. Do not put `RESEND_API_KEY` in the Next.js environment or browser code. After changing Laravel Cloud environment values, redeploy or clear cached config with:

```bash
php artisan config:clear
```

## Deploy and verify

1. Deploy the Laravel API and Next.js frontend changes.
2. Sign in as an Admin and open **Email Logs**. The page requests the current Resend list on load and refreshes every 15 seconds while open.
3. If the API returns a configuration error, confirm `RESEND_API_KEY` and `MAIL_FROM_ADDRESS` on the deployed API, then clear cached config/redeploy.
4. If it returns a Resend API error, check that the API key is valid and can access sent-email metadata, and review Laravel logs for the exception class.

The email-log page does not require `php artisan resend:backfill-email-logs`, an email-log table migration, a queue worker, or a webhook to display the live Resend list. The existing webhook and local log tables can remain for application-side audit/reconciliation, but they are not the page's data source.

## Data returned to the page

- The Laravel endpoint calls Resend's `emails->list()` API and follows Resend cursors. Search, date, and status filters are applied server-side to those provider results.
- Resend's list endpoint returns sent-email metadata such as recipient, sender, subject, creation time, and latest event. It does not return message body or attachments.
- The page is intentionally app-scoped: it matches the exact configured sender, a single recipient, and recognized Hype Event Hub subject types (`Your QR pass:`, `Invitation:`, and `Reset Password Notification`).
- The Resend list API has no total-count or queued-message listing. Pagination is cursor-based, and the UI does not show a total count. **Queued** is therefore not offered as a live Resend status filter.
- The browser never contacts Resend directly and never receives the API key.

## Optional delivery webhooks

The live list reports the latest status Resend exposes each time the page refreshes. If you also want Resend to push delivery changes into the local audit tables, configure a webhook at:

```text
https://api.hypeeventhub.com/api/webhooks/resend
```

Set `RESEND_WEBHOOK_SECRET=whsec_...` on the Laravel API and subscribe to `email.sent`, `email.delivered`, `email.delivery_delayed`, `email.bounced`, `email.complained`, `email.opened`, `email.clicked`, `email.failed`, and `email.suppressed`. The live Email Logs page does not depend on this webhook.

## If no rows appear

- Confirm there are messages in the Resend Emails page within the selected date range.
- Confirm those messages use the exact `MAIL_FROM_ADDRESS` value deployed to Laravel Cloud.
- Confirm their subject begins with one of the recognized Hype Event Hub subject patterns above.
- Choose **All time** to rule out the default Last 15 days filter.
- Check the browser Network panel for `GET /api/email-logs`: `503` means Laravel is missing the Resend API key or sender configuration; `502` means the Resend API request failed. Both responses contain a safe explanation, and Laravel logs contain the exception class without exposing the key.
