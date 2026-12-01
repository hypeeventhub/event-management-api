# External Attendance View Implementation Plan

> **For agentic workers:** Implement in the current workspace and preserve unrelated user changes. Do not add or run automated tests unless the user asks for testing.

**Goal:** Give event admins a revocable, read-only link for external viewers to see attendance, custom registration-form answers, seating, and matching XLSX/CSV exports.

**Architecture:** Store one SHA-256 hash of a cryptographically random bearer token per event. Owner-only API endpoints create/replace and revoke the link; public throttled endpoints resolve the token and return only approved fields. A standalone Next.js page renders a paginated/filterable list, on-demand custom-answer dialog, and table-by-table seating chart, while the admin attendee page manages the link.

**Tech Stack:** Laravel, Eloquent migrations, Laravel API routes, Next.js App Router, SWR/fetch, `write-excel-file`.

**Spec:** `event-api/docs/superpowers/specs/2026-12-01-external-attendance-view.md`

## Global Constraints

- Only event owners with the Admin role can create, replace, or revoke share links.
- Public access is read-only and uses an opaque bearer token; never expose the token hash.
- Share list contains attendee name, registration status, check-in status, and table/seat when enabled. A separate on-demand endpoint returns only custom registration-form answers.
- Both exports apply the selected check-in filter and sort order, and exclude custom answers.
- Hide seating UI and seat fields when seating is disabled.
- Unknown and revoked tokens return the same not-found response.
- Public share responses must not be cached, indexed, or leak tokens through referrers.

## Review Focus

- Replacing a link invalidates the old token immediately; the create endpoint returns the raw token only once.
- Revoked and malformed tokens reveal no event or registration details.
- Empty, filtered, and final pagination pages render without errors.
- `check_in=checked_in|not_checked_in` filters by accepted check-in records; `sort=newest_registered|oldest_registered|name_az|name_za` orders by registration time or attendee name, consistently for page and exports.
- The registration-form endpoint scopes encrypted registration keys to the shared event and omits system fields, email, and registration IDs.
- Seating disabled hides both the seating chart and seat export fields.
- Exports include the same share-safe fields as the page and omit all admin-only data.

---

### Task 1: Persist and manage event share links

**Files:**
- Create: `event-api/database/migrations/2026_12_01_000000_create_event_attendance_share_links_table.php`
- Create: `event-api/app/Models/EventAttendanceShareLink.php`
- Modify: `event-api/app/Models/Event.php`
- Create: `event-api/app/Http/Controllers/AttendanceShareController.php`
- Modify: `event-api/routes/api.php`

**Interfaces:**
- Owner-only `GET /api/events/{event}/attendance-share-link` returns whether an active link exists and its creation time, never its token.
- Owner-only `POST /api/events/{event}/attendance-share-link` creates or replaces a link and returns the raw token once.
- Owner-only `DELETE /api/events/{event}/attendance-share-link` revokes the active link.
- Public `GET /api/public/attendance/{token}` returns paginated share-safe registrations and event metadata.
- Public `GET /api/public/attendance/{token}/seating?table_number=N` returns one table's seats only when seating is enabled.
- Public `GET /api/public/attendance/{token}/registrations/{form_key}/answers` returns a registration's custom answers only when the encrypted form key resolves to a registration under that shared event.

- [x] Add event-scoped token-hash persistence and Eloquent relationship.
- [x] Implement token creation, hash lookup, owner authorization, revocation, privacy headers, and public rate limiting.
- [x] Keep public responses restricted to event title, seating configuration, and attendee name/status/check-in/seat fields.
- [x] Add a throttled, event-scoped custom-answer response that omits system form fields and raw registration identifiers.

### Task 2: Build the public read-only attendance page

**Files:**
- Create: `event-management/app/shared-attendance/[token]/page.js`
- Create: `event-management/components/attendees/shared-attendance-view.js`
- Create: `event-management/lib/shared-attendance.mjs`
- Create: `event-management/components/attendees/shared-registration-form-dialog.js`

**Interfaces:**
- Public route: `/shared-attendance/{token}`.
- Fetch attendee pages from `/api/public/attendance/{token}?check_in=all|checked_in|not_checked_in&sort=newest_registered|oldest_registered|name_az|name_za`; fetch selected table data from `/api/public/attendance/{token}/seating?table_number=N`.
- Fetch an attendee's custom answers on demand from `/api/public/attendance/{token}/registrations/{form_key}/answers` and display them in a read-only dialog.
- Render event name, filter, search, check-in/registration status, and assigned seat; render a table selector and occupied/available seating chart only if enabled.
- Provide XLSX and CSV exports containing the current filter's share-safe list fields; never include custom answers.

- [x] Add loading, not-found/revoked, empty, and error states.
- [x] Add responsive attendee list, pagination/search controls, and the optional seating chart.
- [x] Add client-side XLSX and CSV downloads that page through all registrations without requesting admin-only fields.
- [x] Add the “All check-ins”, “Checked in”, and “Not checked in” filter plus the four requested sort options; exports use the selected filter and sort.
- [x] Add per-attendee read-only form views for custom answers only; keep answers out of the exports.

### Task 3: Add share-link controls to attendee management

**Files:**
- Modify: `event-management/app/events/[id]/attendees/page.js`
- Create: `event-management/components/attendees/attendance-share-control.js`
- Modify: `event-management/lib/shared-attendance.mjs`

- [x] Show active-link status and create/replace/revoke actions to the authenticated admin.
- [x] Display the generated URL once with copy feedback; replacing requires a clear confirmation because it invalidates the previous URL.
- [x] Disclose that viewers can see submitted custom registration-form answers.
- [x] Refresh link status after mutations and keep all attendee edit/check-in/seating controls out of the public page.

### Task 4: Static verification

**Files:**
- Review all files changed in Tasks 1–3.

- [x] Run PHP syntax checks for the new migration, model, and controller.
- [x] Run ESLint on the new frontend files; verify the public and admin share routes are registered.
- [x] Review the changed implementation for token exposure and exports that exceed the approved data scope.

Note: Linting the existing attendee page also reports a pre-existing `react-hooks/set-state-in-effect` issue at line 124. New frontend files pass ESLint. Automated tests were not added or run.
