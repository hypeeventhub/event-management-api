# External Attendance View Link

## Goal

Let an event admin share a read-only attendance page with external viewers. The page includes attendee check-in information, the seating arrangement, and Excel/CSV downloads without exposing admin controls or requiring an external viewer to sign in.

## Decisions

- Each event has at most one active external attendance link. An admin can create, copy, replace, or revoke it from the attendee management page.
- The link uses a cryptographically random bearer token. Store only a hash of the token. Replacing or revoking the link invalidates the previous link immediately.
- The share page is read-only and does not include the admin sidebar or navbar.
- Show event title and a paginated, searchable attendee list with attendee name, registration status, check-in status, and assigned table and seat.
- When seating is enabled, show a visual seating chart with occupied and available seats. Hide the seating tab and all seat fields when seating is disabled.
- Offer XLSX and CSV downloads. Both exports contain the same limited fields as the attendee list, including table and seat when enabled.
- Do not expose attendee email addresses, registration codes, custom form answers, voting activity, or admin actions through the share link or its exports.
- Return no-store/no-referrer responses, discourage indexing, and rate-limit public share endpoints.

## Architecture

- Add event-scoped share-link persistence with a token hash, creator, creation timestamp, and revocation timestamp.
- Add authenticated, event-owner-only endpoints to create/replace and revoke the link.
- Add a public, rate-limited read endpoint that resolves the raw token by hash and returns only the share-safe event, attendee, and seating fields. Never return the stored hash.
- Add an external Next.js route that calls the public endpoint and renders the read-only list, seating chart, and export actions.
- Add a share-link control to the admin attendee page. The control can display and copy the active URL and replace or revoke it.

## Acceptance Criteria

1. Only an event owner with the Admin role can create, replace, or revoke its share link.
2. The public link works without a login, but cannot create, edit, assign, check in, or delete anything.
3. Replacing or revoking a link makes the old URL return not found immediately.
4. The external attendee list and both export formats contain only the approved fields.
5. The seating chart and seat fields appear only when seating is enabled.
6. Invalid, revoked, or unknown tokens do not reveal whether an event or attendee exists.
