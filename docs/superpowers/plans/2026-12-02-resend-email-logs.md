# Resend Email Logs Implementation Plan

> **For agentic execution:** implement this plan in order. Keep the Resend API key and webhook secret on the Laravel server only. Do not store message bodies or QR credentials. Do not add or run automated tests unless requested.

> **Architecture update (2026-12-02):** The user later chose live reads from Resend's List Sent Emails API and explicitly rejected the import/backfill method for the Email Logs page. This supersedes the local-database read path below: Laravel now proxies the Resend list API, applies the app-only filters, and the page refreshes every 15 seconds. The backfill command/webhook are not required to display logs.

**Goal:** Deliver an Admin-only email activity page for Hype Event Hub messages sent through Resend, with recipient/date/status filters and accurate status updates from signed Resend webhooks.

**Architecture:** Create a local metadata log before each app email is queued or sent. Associate the local row with Resend's message ID after Laravel's `MessageSent` event, and update delivery status from signature-verified webhook events. Use the existing Resend PHP SDK for the paginated historical backfill and webhook signature verifier. Add a role-protected paginated API and a responsive Next.js page that reads only the local database.

**Stack:** Laravel 12, PHP 8.2, MySQL, installed `resend/resend-php` 1.16, Next.js JavaScript, Axios, SWR, shadcn/ui, Tailwind CSS.

**Approved design:** [2026-12-02-resend-email-logs-design.md](../specs/2026-12-02-resend-email-logs-design.md)

---

## Task 1: Add the email log schema and model

**Files:**

- Create `event-api/database/migrations/2026_12_02_000000_create_outbound_email_logs_tables.php`
- Create `event-api/app/Models/OutboundEmailLog.php`
- Create `event-api/app/Models/ResendWebhookEvent.php`

**Steps:**

1. Add `outbound_email_logs` with a UUID tracking key, nullable unique Resend email ID, nullable event ID (`nullOnDelete`), recipient, subject, app email type, normalized current status, queued/sent/last-event timestamps, and timestamps.
2. Add indexes for provider ID, tracking ID, email/date, status/date, and event/date access patterns. Keep fields bounded and avoid storing message HTML, text, attachments, raw webhook JSON, registration codes, or QR content.
3. Add `resend_webhook_events` with unique Resend/Svix event ID, Resend email ID, nullable local log ID, event type, provider timestamp, and timestamps. This table supports duplicate suppression and safe reconciliation without saving full payloads.
4. Add model casts and the `belongsTo`/`hasMany` relations. Keep status as a string so new Resend event types do not require a schema change.
5. Leave the existing `email_invitations` table and event invitation history behavior intact.

**Verification:** Review migration rollback behavior and confirm nullable event deletion preserves the email log.

## Task 2: Implement local logging for new application emails

**Files:**

- Create `event-api/app/Services/OutboundEmailLogService.php`
- Create `event-api/app/Listeners/RecordSentOutboundEmail.php`
- Update `event-api/app/Mail/RegistrationConfirmation.php`
- Update `event-api/app/Mail/EventInvitation.php`
- Update `event-api/app/Http/Controllers/PublicRegistrationController.php`
- Update `event-api/app/Services/AttendeeCsvImportService.php`
- Update `event-api/app/Http/Controllers/EventRegistrationEmailController.php`
- Update `event-api/app/Http/Controllers/EventController.php`
- Register the listener using the Laravel 12 event-discovery convention or the existing provider setup.

**Steps:**

1. Add service methods to create a `queued` log row, attach its local tracking ID to the mailable, set the Resend ID and `sent` state after provider acceptance, and mark a row `failed` after queue/send failures. Keep error details out of the log table.
2. Add a stable private application tracking header to each tracked mailable. The Laravel Resend transport already adds `X-Resend-Email-ID` after a successful API call; the listener reads both IDs from the sent message and updates the local row.
3. For public registration, CSV import, and QR resend, create the local row before `Mail::queue`. If dispatch throws, mark it failed immediately. Add the mailable's queue-failure callback so a message that exhausts worker attempts becomes failed.
4. For invitations, preserve the current synchronous send flow and `email_invitations` audit status. Create a unified log row before each send; update it to sent from `MessageSent`, or failed in the existing catch path.
5. In the sent-message listener, also record successful Resend emails that have no explicit tracking header (for example, Laravel password-reset notifications). Match the configured sender and create a generic application-email row if its subject is not one of the known app types. This keeps the app log complete without recording SMTP/log-driver messages.
6. Preserve staging behavior: when the existing environment rule suppresses registration mail, do not create a misleading queued/sent log row.
7. Keep current API responses and message content unchanged.

**Verification:** Trace all four existing send paths and ensure every successful send has one local row; confirm each failure path updates its own row and does not leak registration credentials.

## Task 3: Add the Resend webhook receiver

**Files:**

- Create `event-api/app/Http/Controllers/ResendWebhookController.php`
- Update `event-api/routes/api.php`
- Update `event-api/config/services.php`
- Update `event-api/.env.example`

**Steps:**

1. Add `services.resend.webhook_secret` from `RESEND_WEBHOOK_SECRET`; do not read or print the production `.env` file.
2. Add a public `POST /api/webhooks/resend` route outside `auth:sanctum` and Admin routes. Exclude Sanctum's frontend-stateful middleware for this server-to-server endpoint and apply a reasonable webhook-specific throttle.
3. Verify the signature using `Resend::client(config('services.resend.key'))->webhooks->verify(...)`, passing the raw request body and the `svix-id`, `svix-timestamp`, and `svix-signature` headers. Reject invalid signatures before parsing or persisting anything.
4. Validate the verified event shape and required identifiers (`type`, provider event ID, provider timestamp, email ID, recipient metadata). Support sent, delivered, delivery delayed, bounced, complained, opened, clicked, failed, and suppressed event types.
5. In a database transaction, insert the unique event receipt and update the matching email log by Resend email ID when present. If no Hype log row matches yet, retain the receipt with a null log ID; do not create an email row from an unmatched account-wide webhook.
6. When `MessageSent` or the backfill later associates an app row with that Resend email ID, attach and replay its pending receipts in provider timestamp order. Ignore status updates older than `last_event_at`.
7. Return a successful acknowledgment for an already processed duplicate event. Persist only event ID, Resend email ID, optional local log ID, type, and timestamp, not the complete webhook body.

**Verification:** Use PHP syntax inspection and check the route is public but signature-protected; confirm repeated delivery cannot duplicate or roll back status.

## Task 4: Add a resumable Resend metadata backfill command

**Files:**

- Create `event-api/app/Console/Commands/BackfillResendEmailLogs.php`
- Update `event-api/routes/console.php` only if needed for command registration
- Add operator instructions to `event-api/docs/resend-email-logs-deployment.md`

**Steps:**

1. Add an Artisan command such as `php artisan resend:backfill-email-logs` using the already-installed Resend PHP SDK and server-side `RESEND_API_KEY`.
2. Request pages with the SDK's supported `limit`, `after`, and `before` cursor options; continue until the API reports no more results or an optional operator-supplied cutoff is reached.
3. Upsert by Resend email ID. Import only exact configured sender matches and known subject patterns for Hype Event Hub registration confirmations, event invitations, and password reset notifications. Skip and count records whose source cannot be confidently classified; do not import all messages from a shared Resend account. After each upsert, attach and replay any pending webhook receipts for that Resend email ID.
4. Normalize provider `last_event` values to the same status strings used by the webhook. Store only provider metadata and the provider-created timestamp.
5. Make the command safe to rerun and provide a concise summary of imported, updated, skipped, and failed records without printing recipient addresses or message contents.

**Verification:** Confirm cursor progress, idempotent upserts, app-only filters, and safe output by code inspection and command help output.

## Task 5: Add the Admin email-log API

**Files:**

- Create `event-api/app/Http/Controllers/AdminEmailLogController.php`
- Update `event-api/routes/api.php`

**Steps:**

1. Add `GET /api/email-logs` within the existing `auth:sanctum` + `role:Admin` route group.
2. Validate `search`, `period`, `status`, `page`, and `per_page`; cap page size to a small maximum (for example 100).
3. Apply email prefix/partial search, supported date presets (15, 30, 90 days, all time), and an allowlist of statuses. Default to the last 15 days and all statuses.
4. Return Laravel's normal paginated response with only `recipient`, `subject`, `email_type`, `status`, `sent_at`, `last_event_at`, and a safe event title when available. Do not return provider secrets, QR information, message body, registration code, or raw event payload.
5. Sort by latest event time, falling back to sent/queued time, newest first.

**Verification:** Inspect route middleware and response resource fields; ensure no row can be fetched by a non-Admin.

## Task 6: Add the Admin Email Logs page and sidebar link

**Files:**

- Create `event-management/app/email-logs/page.js`
- Update `event-management/lib/role-routing.mjs`
- Update `event-management/components/dashboard/sidebar.js`

**Steps:**

1. Add `/email-logs` to the Admin-only route allowlist and Admin navigation. Add a `Mail` icon mapping. Keep Scanner navigation unchanged.
2. Build the page using the existing `RoleGate`, `Sidebar`, `TopHeader`, `Card`, `Input`, shadcn select components, Axios API client, and SWR patterns used by the History/Duplicate Attendees pages.
3. Match the supplied filter row: email search with search icon, date selector defaulting to **Last 15 days**, and status selector defaulting to **All Statuses**.
4. Debounce search, reset pagination when filters change, and request server-side pages. Provide the selected status labels, loading/error/empty states, result count, and previous/next controls.
5. Render a responsive table with recipient, subject/type, status badge, and sent/last-event time. Keep the existing cream/orange dashboard styling and support horizontal table scrolling on narrow screens.
6. Do not add message preview, resend actions, or body/attachment access to this page.

**Verification:** Check role routing, responsive table structure, default filters, and that all browser requests use the local Admin API rather than Resend.

## Task 7: Document production configuration and rollout

**Files:**

- Create `event-api/docs/resend-email-logs-deployment.md`

**Steps:**

1. Document the one new environment value: `RESEND_WEBHOOK_SECRET`, obtained from the Resend webhook details page. Never place `RESEND_API_KEY` in the frontend environment.
2. Document the public production webhook URL and the supported email event subscriptions.
3. Document deployment sequence: configure environment, deploy schema/code, run `php artisan migrate --force`, clear cached config, configure/verify the webhook, then run the backfill command.
4. Explain that historical backfill is best-effort app-only when another application shares the same sender and subject patterns; ambiguous records are skipped. New Hype Event Hub mail is scoped using local tracking.
5. Include operational notes for rerunning the idempotent backfill and checking webhook delivery failures in Resend.

**Verification:** Review setup instructions against the Laravel Cloud deployment flow already used by this project, without changing production settings.

## Completion checklist

- Admin-only Email Logs page with the requested search/date/status controls is complete.
- All current Hype Event Hub Resend sends are recorded locally, with failures captured at dispatch or worker time.
- Historical Resend metadata backfill is resumable and idempotent.
- Verified, deduplicated webhook events update status chronologically.
- The API response contains metadata only and remains Admin-only.
- Production configuration and rollout steps are documented.
- Run syntax/lint/diff checks on changed files; do not add or run automated tests unless requested.
