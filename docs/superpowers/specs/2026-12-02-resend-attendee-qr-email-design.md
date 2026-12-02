# Resend Attendee QR Email

## Intent

Let an event admin resend the existing registration confirmation email, including its QR pass and PDF download link, from an attendee's row. This helps an attendee recover their pass without creating another registration or changing its registration code.

## Goals

- Add a per-attendee **Resend QR email** action to the existing Attendees table.
- Ask for confirmation before queueing the email.
- Send the existing `RegistrationConfirmation` mailable to the email saved on that registration.
- Keep the action limited to an authenticated Admin who owns the selected event and registration.
- Show a clear queued, staging-disabled, or failed result without returning registration credentials from the API.

## Non-goals

- Change the QR email template, QR image, registration code, or signed PDF link behavior.
- Let the admin edit the recipient address in the resend flow.
- Create a new registration or expose a public resend endpoint.

## Approaches

1. **Confirmed server-side resend (selected):** the row action opens a confirmation dialog; confirmation calls an Admin-only, event-owner-scoped endpoint that loads that event's registration and queues the existing mailable to the stored attendee email. This reuses the current mail content and keeps recipient selection and authorization on the server.
2. **Immediate server-side resend:** the same endpoint queues on the first click. It is a little faster, but makes accidental repeat messages more likely; the user chose confirmation first.
3. **Frontend-only resend or a separate email template:** neither fits the existing architecture. The browser cannot securely send through the configured mail provider, and duplicating the template would risk content drifting from normal registration email.

## Behavior and constraints

- The row action is available for confirmed registrations. It opens a confirmation dialog naming the attendee; cancel sends nothing.
- While the request is in progress, prevent repeat clicks for that row.
- The endpoint accepts no recipient or message content. It verifies the Admin owns the event and that the registration belongs to it, then queues the same `RegistrationConfirmation` used by registration.
- The endpoint returns a generic status only. Do not include attendee email, registration ID/code, QR data, or download URL in the response.
- Preserve the current staging rule that disables registration confirmation emails. Production follows the existing queue and mail configuration.
- On successful queueing, show a success notice. On an error, show a retryable message; do not claim delivery, because queue acceptance is not email delivery.

## Design calls

- Use the current action-column icon-button style and the existing dialog/button styles.
- Use a `Mail` icon with an accessible label and tooltip.
- Keep email content and QR generation in `RegistrationConfirmation`.
- Add an authenticated Admin POST route and an event-scoped controller lookup following current owner-check patterns.

## Verification

- Check PHP syntax and route middleware/registration scoping.
- Run ESLint on the changed frontend files and diff checks.
- Do not add or run automated tests unless requested.
