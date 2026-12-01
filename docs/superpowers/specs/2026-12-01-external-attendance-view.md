# External Attendance View Link

## Goal

Let an event admin share a read-only attendance page with external viewers. The page includes attendee check-in information, the seating arrangement, and Excel/CSV downloads without exposing admin controls or requiring an external viewer to sign in.

## Decisions

- Each event has at most one active external attendance link. An admin can create, copy, replace, or revoke it from the attendee management page.
- The link uses a cryptographically random bearer token. Store only a hash of the token. Replacing or revoking the link invalidates the previous link immediately.
- The share page is read-only and does not include the admin sidebar or navbar.
- Show event title and a paginated, searchable attendee list with attendee name, registration status, check-in status, and assigned table and seat.
- Include a check-in status filter with “All check-ins”, “Checked in”, and “Not checked in”. Include a sort filter with “Newest registered”, “Oldest registered”, “Name A-Z”, and “Name Z-A”. Apply both selections to the attendee list and both downloads.
- Allow a read-only, on-demand view of each attendee's submitted custom registration form answers.
- When seating is enabled, show a visual seating chart with occupied and available seats. Hide the seating tab and all seat fields when seating is disabled.
- Offer XLSX and CSV downloads. Both exports contain the same limited fields as the attendee list, including table and seat when enabled.
- Keep attendee email addresses, registration codes, system form fields, voting activity, and admin actions out of the share link. Keep custom answers out of both exports.
- Return no-store/no-referrer responses, discourage indexing, and rate-limit public share endpoints.

## Architecture

- Add event-scoped share-link persistence with a token hash, creator, creation timestamp, and revocation timestamp.
- Add authenticated, event-owner-only endpoints to create/replace and revoke the link.
- Add public, rate-limited read endpoints that resolve the raw token by hash and return only the share-safe event, attendee, and seating fields, plus a scoped endpoint for custom answers. Never return the stored hash or registration IDs.
- Add an external Next.js route that calls the public endpoints and renders the read-only list, custom-answer dialog, seating chart, and export actions.
- Add a share-link control to the admin attendee page. The control can display and copy the active URL and replace or revoke it.

## Acceptance Criteria

1. Only an event owner with the Admin role can create, replace, or revoke its share link.
2. The public link works without a login, but cannot create, edit, assign, check in, or delete anything.
3. Replacing or revoking a link makes the old URL return not found immediately.
4. Check-in status and sort selections apply consistently to the attendee list and both export formats.
5. The seating chart and seat fields appear only when seating is enabled.
6. Form details show only custom question labels, descriptions, required markers, options, and submitted answers; no email, registration code, or raw registration ID is exposed.
7. Invalid, revoked, or unknown tokens do not reveal whether an event or attendee exists.
