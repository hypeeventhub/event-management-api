# Event Attendee CSV Import Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [x]`) syntax for tracking.

**Goal:** Let an event admin import attendees from the provided CSV format, apply shared answers to every custom registration question, and queue the regular QR-pass email for every successful registration.

**Architecture:** The Next.js admin page parses `fullname,email` into preview rows and gathers shared answers from the event's active form fields. Two owner-authorized Laravel endpoints provide a no-write validation preview and a final transactional import; final import rechecks capacity and duplicates, creates confirmed registrations and answers, then queues existing QR confirmation emails after commit.

**Tech Stack:** Laravel, Eloquent, Laravel validation/queue, Next.js App Router, React, existing Axios API helper.

**Spec:** `event-api/docs/superpowers/specs/2026-12-01-attendee-csv-import-design.md`

## Global Constraints

- CSV headers are `fullname,email`; header matching ignores case and surrounding whitespace.
- `fullname` is `Last name, First name`; split at the first comma and preserve all words after it as the first name.
- Shared answers apply to every row and are limited to custom fields (`system_key === null`) from the active registration form.
- Only an Admin who owns the selected event may preview or import.
- API revalidates rows, shared answers, duplicate rules, and capacity; client validation is only for preview UX.
- Registrations and answer rows are written together; queue the existing `RegistrationConfirmation` only after commit.
- Do not return registration codes, QR payloads, emails, or raw registration IDs from import endpoints.
- Add or run no automated tests unless the user requests them; use syntax, route, lint, and diff checks for verification.

## Review Focus

- Quoted CSV `fullname` values containing commas are parsed as one cell; malformed or missing comma names are reported by row number.
- Name splitting retains compound first names after the comma and never silently reverses the columns.
- Dropdown/multiple-choice values and checkbox arrays must belong to that active field's configured options.
- Duplicate email rows, existing same-event registrations, group-event duplicates, and full capacity are reported without creating invalid records.
- Email jobs are queued only for committed registrations and use the same QR email/template behavior as public registrations.

---

### Task 1: Build the secure API preview and import flow

**Files:**
- Create: `event-api/app/Http/Controllers/EventRegistrationImportController.php`
- Create: `event-api/app/Services/AttendeeCsvImportService.php`
- Modify: `event-api/routes/api.php`
- Modify: `event-api/app/Http/Controllers/PublicRegistrationController.php` only if a small shared registration helper is needed to keep group-duplicate and registration-code rules consistent.

**Interfaces:**
- Admin-only `POST /api/events/{event:slug}/registrations/import/preview` accepts `rows: [{first_name,last_name,email}]` and `shared_answers: [{form_field_id,answer}]`; returns total, importable row numbers, and row-level validation errors without writing.
- Admin-only `POST /api/events/{event:slug}/registrations/import` accepts the same payload; revalidates under an event row lock, imports only currently valid rows, and returns created/skipped counts, row errors, and email-queue status.
- Shared-answer validation applies each field's required flag and type rules: `short` max 1000, `paragraph` max 5000, `date` as `Y-m-d`, `multiple`/`dropdown` values from configured options, and `checkboxes` arrays containing configured option values.

- [x] Add both routes inside the existing Admin role middleware and enforce event ownership in the controller.
- [x] Validate active form presence, complete custom-field answer coverage, per-row identity/email values, and the 2,500-row request ceiling.
- [x] Implement preview validation for malformed rows, repeated emails in the file, same-event/group duplicates, and capacity without database writes.
- [x] Implement final import in a transaction with an event lock; recheck all constraints, create attendees/confirmed registrations/answer rows, set source to `csv_import`, and skip rows that are no longer valid.
- [x] After commit, dispatch the existing attendee-registration broadcast and queue the existing `RegistrationConfirmation` for each imported registration; honor current staging mail suppression and return only safe summary counts/errors.

### Task 2: Parse the supplied CSV and gather shared answers

**Files:**
- Create: `event-management/lib/attendee-csv-import.mjs`
- Create: `event-management/components/attendees/attendee-csv-import-dialog.js`
- Modify: `event-management/app/events/[id]/attendees/page.js`

**Interfaces:**
- `parseAttendeeCsv(text)` returns `{ rows, errors }`, where each row has its original CSV row number plus normalized `first_name`, `last_name`, and `email`.
- Parse quoted CSV cells, a UTF-8 BOM, case-insensitive/trimmed `fullname` and `email` headers, and the exact `Last name, First name` split convention.
- The dialog receives the selected event's `active_registration_form.fields`; it renders one shared control for every field with `system_key === null` and sends all answers with each preview/import request.

- [x] Add a CSV parser that accepts the provided `fullname,email` shape and reports row-numbered parse/name errors without displaying or logging attendee values.
- [x] Add type-matched controls for text, paragraph, date, dropdown, multiple choice, and checkboxes, using the event's configured options and required flags.
- [x] Add file selection, client-side parse preview, API validation preview, valid/invalid row counts, and row-numbered error details.
- [x] Require explicit confirmation before submitting valid rows to the final import endpoint.
- [x] Show the created/skipped counts and whether QR confirmation emails were queued; do not show registration codes in the admin result panel.

### Task 3: Wire the importer into the event attendees page

**Files:**
- Modify: `event-management/app/events/[id]/attendees/page.js`
- Modify: `event-management/components/attendees/attendee-csv-import-dialog.js`

- [x] Add an **Upload CSV** action on the selected event's Attendees tab, next to the existing attendee export actions.
- [x] Open the import dialog for that event only and pass the active registration form fields.
- [x] On successful import, close or reset the dialog and refresh registrations and seating data; keep current filters and pagination behavior stable.
- [x] Keep import errors local to the dialog/page and preserve view-only behavior on the external shared-attendance page.

### Task 4: Static verification and review

**Files:**
- Review all files changed in Tasks 1–3.

- [x] Run `php -l` on the new controller/service and changed routes.
- [x] Run Laravel route listing for both registration import endpoints.
- [x] Run ESLint on the new parser/dialog and changed attendee page.
- [x] Run `git diff --check` in both API and frontend repositories and review that import responses do not expose emails, codes, QR data, or internal registration IDs.
- [x] Do not add or run automated tests unless the user asks for them.

