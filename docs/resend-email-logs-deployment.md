# Resend Email Logs Deployment

## Required configuration

The Laravel API already uses `RESEND_API_KEY` for Resend. Add the signing secret for the webhook to the API environment:

```dotenv
RESEND_WEBHOOK_SECRET=whsec_...
```

Confirm the API uses `MAIL_MAILER=resend` and that `MAIL_FROM_ADDRESS` matches the sender verified in Resend. The email log records new sends when Laravel's configured mailer is Resend; other local mail drivers do not create Resend log rows.

Get the secret from the webhook's details in the Resend dashboard. Keep both Resend values on the Laravel API. Do not add them to the Next.js environment or browser code.

## Configure the Resend webhook

Create a webhook pointing to:

```text
https://api.hypeeventhub.com/api/webhooks/resend
```

Subscribe to these email events:

- `email.sent`
- `email.delivered`
- `email.delivery_delayed`
- `email.bounced`
- `email.complained`
- `email.opened`
- `email.clicked`
- `email.failed`
- `email.suppressed`

The API verifies each request with Resend's webhook signature before saving it. Configure the endpoint in every Resend environment that should report status into that API environment. For a local API, use a temporary HTTPS tunnel and that webhook's own signing secret.

## Deploy

1. Add `RESEND_WEBHOOK_SECRET` to the Laravel Cloud API environment. Keep the production value separate from local and staging secrets.
2. Deploy the API and frontend changes.
3. Run the migration in the Laravel Cloud command runner:

   ```bash
   php artisan migrate --force
   ```

4. Clear cached configuration after changing the environment:

   ```bash
   php artisan config:clear
   ```

5. Configure or update the Resend webhook URL and event subscriptions.
6. Backfill metadata that Resend still exposes:

   ```bash
   php artisan resend:backfill-email-logs
   ```

   To limit the backfill to a date, use:

   ```bash
   php artisan resend:backfill-email-logs --since=2026-11-01
   ```

The command is safe to rerun. It pages through Resend's email list and updates records by provider email ID.

## Verify in the application

- Sign in with an Admin account and open **Email Logs** from the sidebar.
- Confirm the recipient search, **Last 15 days**, and **All Statuses** filters load from the Laravel API.
- Send a registration confirmation or invitation and confirm it appears as Sent after Resend accepts it.
- Confirm a later Resend webhook updates the row (for example, to Delivered, Bounced, or Suppressed).
- Confirm a Scanner account cannot see the sidebar item or access the API.
- Confirm the frontend network requests go to the Laravel API and do not contain either Resend secret.

Registration confirmations are queued, so the Laravel Cloud worker process must be running for those rows to advance from Queued to Sent. The invitation send path currently sends synchronously.

## Backfill scope

Resend's email list is account-wide. The command imports only records with the exact configured `MAIL_FROM_ADDRESS`, one recipient, and a known Hype Event Hub subject (`Your QR pass:`, `Invitation:`, or `Reset Password Notification`). If another application shares the same sender and exact subject patterns, historical metadata alone cannot prove which application sent that message; ambiguous records should be skipped. New Hype Event Hub sends are identified by Laravel's Resend message event and provider ID. Webhook events for unknown subject types are saved only when their provider email ID already matches a local Hype Event Hub email row.

## Troubleshooting

- **Webhook returns 503:** check `RESEND_WEBHOOK_SECRET` and `RESEND_API_KEY` are set on the Laravel API and clear cached config.
- **Webhook returns 401:** confirm the secret matches the selected Resend webhook and that the endpoint receives the unmodified request body and `svix-*` headers.
- **Rows remain Queued:** confirm the Laravel queue worker is running and inspect the Laravel worker logs for mail failures.
- **No historical messages appear:** confirm the configured sender matches Resend's `from` value, the subject is one of the supported Hype Event Hub email types, and Resend still exposes that message in the email list.
- **Status is Sent but not Delivered:** Resend accepted the message, but no delivery event has been recorded yet. Check the webhook delivery attempts in Resend.
