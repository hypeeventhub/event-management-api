# Event Attendee CSV Import Design

## Intent

Let an event admin register a batch of attendees for one specific event from a CSV file, while applying one shared answer per custom registration question to every attendee in that batch. Send each successfully imported attendee the existing registration confirmation email containing their QR pass and registration code.

## Goals

- Add an admin-only CSV import action to that event's Attendees page.
- Accept the provided CSV shape: `fullname,email`.
- Parse `fullname` as `Last name, First name`, splitting on the first comma and trimming both sides. Keep all text after the comma as the first name (for example, `Doe, John Daniel` becomes last name `Doe`, first name `John Daniel`).
- Display every custom field from the event's active registration form in the upload flow. Render each field using its form type and existing options; the chosen/entered value is saved for every imported attendee.
- Validate required shared answers, field types, email values, event capacity, and duplicates before creating registrations. Show row-level errors and import only valid rows after admin confirmation.
- Create confirmed registrations with unique registration codes, QR token hashes, and registration-answer rows.
- Queue the existing QR registration confirmation email after database writes succeed; do not generate email inline as part of the registration request.

## Non-goals

- Per-attendee custom-answer columns in the CSV.
- Editing existing attendees or registrations through the CSV importer.
- Emailing any address other than the email on that CSV row.
- Including registration codes or QR data in the API import response.

## Approaches

1. **CSV identity columns with shared form values (selected):** CSV contains attendee identity (`fullname,email`). The admin sets each custom form answer once in the upload interface, and the same answers are recorded for every valid row. This matches the requested workflow and the provided CSV.
2. **Per-attendee answer columns:** Add one CSV column per custom question so each row can carry different answers. This is more flexible but conflicts with the requested batch-wide values and complicates the CSV template.

## UX and data flow

1. From an event's Attendees page, an admin chooses **Upload CSV** and selects a CSV with `fullname,email` headers. Header matching is case-insensitive and ignores surrounding whitespace; quoted CSV fields must be supported so the comma inside `fullname` remains part of that name field.
2. The upload dialog shows the active registration form's custom fields. System identity fields are populated from the CSV and are not repeated as shared-answer inputs. Dropdown and multiple-choice controls use the event's configured choices; checkboxes allow multiple selections; text, paragraph, and date controls match their field types.
3. The dialog previews the row count and any invalid rows (malformed name, invalid email, duplicate email in the file, already registered for the event, or group-event duplicate). It also validates shared answers against required flags and configured options. No records are written before the admin confirms.
4. Confirmation imports valid rows and reports created and skipped counts with row numbers and readable validation reasons. A retry does not create duplicate registrations because existing-event/group duplicate checks are applied again on the server.
5. The server revalidates all data and capacity while locking the event. Registration rows and answers are committed together. After commit, queue the same `RegistrationConfirmation` mailable used by public registration for each created registration. Respect existing environment behavior for email delivery.

## Security and consistency

- Import endpoints require the Admin role and ownership of the selected event.
- Never trust client-side CSV parsing, custom answers, capacity, or duplicate results; repeat relevant validation on the API.
- Store only server-generated registration codes and QR token hashes. Return counts and row errors, not codes, email contents, or QR payloads.
- Keep import writes transactional for the accepted rows. Do not queue email for a row that did not commit.
- Apply existing required first-name, last-name, email, capacity, same-event duplicate, and group-event duplicate rules.

## Acceptance criteria

1. An admin can import the provided `fullname,email` CSV shape into a selected event; a scanner/non-admin cannot.
2. `Last name, First name` parsing preserves multi-word first names and rejects missing either side of the comma.
3. Every custom question appears in the import form and its shared answer is saved for all accepted attendees using the active form's field ID and the correct type/option values.
4. Invalid rows and invalid shared answers are reported before creation; valid rows can be confirmed and imported without duplicating existing registrations.
5. Event capacity cannot be exceeded by concurrent registration/import operations.
6. Each successfully imported attendee receives the standard queued QR email with their QR pass and registration code; failed rows receive none.
7. API responses never include registration codes, QR payloads, or raw registration identifiers.
