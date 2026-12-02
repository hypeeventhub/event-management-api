# Resend Attendee QR Email Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [x]`) syntax for tracking.

**Goal:** Allow an event admin to resend a confirmed attendee’s existing QR registration email after confirming the action.

**Architecture:** Add an authenticated Admin endpoint scoped to an owned event and one of its registrations. The endpoint queues the existing `RegistrationConfirmation` to the attendee’s saved email, while the attendee table adds a confirmation dialog and reports queue status without changing the registration.

**Tech Stack:** Laravel API, existing queued Laravel Mailable, Next.js App Router, existing Axios helper and UI dialog/button components.

**Spec:** `event-api/docs/superpowers/specs/2026-12-02-resend-attendee-qr-email-design.md`

## Global Constraints

- The row action is available for confirmed registrations. It opens a confirmation dialog naming the attendee; cancel sends nothing.
- While the request is in progress, prevent repeat clicks for that row.
- The endpoint accepts no recipient or message content. It verifies the Admin owns the event and that the registration belongs to it, then queues the same `RegistrationConfirmation` used by registration.
- The endpoint returns a generic status only. Do not include attendee email, registration ID/code, QR data, or download URL in the response.
- Preserve the current staging rule that disables registration confirmation emails. Production follows the existing queue and mail configuration.
- On successful queueing, show a success notice. On an error, show a retryable message; do not claim delivery, because queue acceptance is not email delivery.
- Do not add or run automated tests unless requested; use syntax, route, lint, and diff checks for verification.

## Review Focus

- A registration ID from another event must not be accessible through this endpoint; resolve it only through the selected event’s `registrations()` relationship.
- Cancelled or rejected registrations must not receive an active QR pass email; reject them server-side and omit the action in the UI.
- A queue exception must return a generic retryable error and must not claim success or log the recipient/code.
- Staging must return a disabled status without queueing; production must queue the existing mailable.
- Repeated clicks must be blocked while the first request is pending, and the confirmation dialog must not send before the admin confirms.

---

### Task 1: Add the owner-scoped resend API endpoint

**Files:**
- Create: `event-api/app/Http/Controllers/EventRegistrationEmailController.php`
- Modify: `event-api/routes/api.php`

**Interface:**
- `POST /api/events/{event:slug}/registrations/{registrationId}/resend-confirmation`
- No request body is required or accepted for the recipient.
- Success response: `{message: string, email_status: "queued" | "disabled"}`.
- Return a generic error response if queueing fails; never return recipient or registration credentials.

- [x] Add the endpoint inside the existing authenticated Admin route group.
- [x] Verify the current Admin owns the event and resolve the confirmed registration through `$event->registrations()`; return 404 for an unknown or cross-event registration and reject non-confirmed status.
- [x] Load the attendee and event, queue `RegistrationConfirmation` to the attendee’s stored email, and return `email_status: "queued"` without claiming delivery.
- [x] Honor `app()->environment('staging')` by skipping queueing and returning `email_status: "disabled"`.
- [x] Catch queue failures, log only safe diagnostic context, and return a generic retryable error.
- [x] Run `php -l` on the new controller and `routes/api.php`; inspect route middleware with `php artisan route:list --path=resend-confirmation -v`.

### Task 2: Add the confirmation action to the attendee table

**Files:**
- Modify: `event-management/app/events/[id]/attendees/page.js`

**Consumes:** The endpoint from Task 1 and the existing `Dialog`, `Button`, `api`, and icon-button patterns.

- [x] Add an accessible `Mail` icon action for confirmed registrations in the existing Action column.
- [x] Clicking the action opens a confirmation dialog naming the attendee; cancel closes it without a request.
- [x] On confirm, POST to `/api/events/${id}/registrations/${registration.id}/resend-confirmation` with no recipient fields.
- [x] Disable confirmation and the row action while the request is pending to prevent duplicates.
- [x] Show the queued or staging-disabled result. On request failure, keep the dialog retryable and show a generic error; do not show registration code or QR data.
- [x] Preserve existing attendee, check-in, voting, and answered-form actions.

### Task 3: Static verification and review

**Files:**
- Review the controller, route, and attendee page changes from Tasks 1–2.

- [x] Run `php -l` on the controller and routes; inspect the route’s Sanctum and Admin middleware.
- [x] Run ESLint on the changed attendee page and `git diff --check` in both repositories.
- [x] Compare any attendee page lint finding to the base revision so pre-existing issues are identified accurately.
- [x] Review that the endpoint derives the recipient from the event-scoped registration and only returns generic queue status.
- [x] Do not add or run automated tests unless requested.
