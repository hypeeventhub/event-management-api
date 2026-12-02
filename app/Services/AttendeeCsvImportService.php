<?php

namespace App\Services;

use App\Events\AttendeeRegistered;
use App\Mail\RegistrationConfirmation;
use App\Models\Attendee;
use App\Models\Event;
use App\Models\Registration;
use App\Models\RegistrationAnswer;
use App\Models\RegistrationForm;
use App\Support\RegistrationIdentity;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class AttendeeCsvImportService
{
    public function preview(Event $event, array $rows, array $sharedAnswers): array
    {
        $result = $this->processRows($event, $rows, $sharedAnswers, import: false);

        return [
            'total' => count($rows),
            'importable_rows' => $result['importable_rows'],
            'errors' => $result['errors'],
        ];
    }

    public function import(Event $event, int $ownerId, array $rows, array $sharedAnswers): array
    {
        $result = DB::transaction(function () use ($event, $ownerId, $rows, $sharedAnswers): array {
            $lockedEvent = Event::query()->where('created_by', $ownerId)->lockForUpdate()->findOrFail($event->id);

            return $this->processRows($lockedEvent, $rows, $sharedAnswers, import: true);
        }, attempts: 5);

        $created = count($result['registrations']);

        return [
            'total' => count($rows),
            'created' => $created,
            'skipped' => count($rows) - $created,
            'errors' => $result['errors'],
            'emails' => $this->notifyAttendees($result['registrations']),
        ];
    }

    private function processRows(Event $event, array $rows, array $sharedAnswers, bool $import): array
    {
        if ($event->ends_at->isPast()) {
            throw ValidationException::withMessages(['event' => 'Attendees cannot be imported into a finished event.']);
        }

        $form = $event->activeRegistrationForm()->with('fields.options')->first();
        if (! $form) {
            throw ValidationException::withMessages(['event' => 'This event does not have an active registration form.']);
        }

        $answers = $this->validateSharedAnswers($form, $sharedAnswers);
        [$candidates, $errors] = $this->validateRows($rows);
        $remaining = $event->capacity === null ? null : max(0, $event->capacity - $event->registrations()
            ->whereNotIn('status', ['cancelled', 'rejected'])
            ->count());

        // Fetch existing profiles in one read. Import rechecks them after taking the attendee lock.
        $attendees = Attendee::query()
            ->whereIn('email_normalized', array_column($candidates, 'email'))
            ->get()
            ->keyBy('email_normalized');
        $registeredAttendees = $event->registrations()->pluck('attendee_id')->flip();

        $importableRows = [];
        $registrations = [];
        $answerRecords = [];

        foreach ($candidates as $row) {
            $attendee = $attendees->get($row['email']);
            if ($import && ($attendee || $remaining !== 0)) {
                $attendee = $this->findOrCreateAttendee($row, $attendee);
            }

            $error = match (true) {
                $attendee && $registeredAttendees->has($attendee->id) => 'This email is already registered for the event.',
                $attendee && RegistrationIdentity::hasDuplicateGroupRegistration(
                    $event,
                    $attendee,
                    $row['first_name'],
                    $row['last_name'],
                    forUpdate: $import,
                ) => 'This attendee is already registered for another event in this group.',
                $remaining === 0 => 'This event has reached its capacity.',
                default => null,
            };

            if ($error !== null) {
                $errors[] = ['row_number' => $row['row_number'], 'message' => $error];

                continue;
            }

            $importableRows[] = $row['row_number'];
            if ($remaining !== null) {
                $remaining--;
            }

            if ($import) {
                $registration = $this->createRegistration($event, $form, $attendee);
                $registrations[] = ['registration' => $registration, 'recipient' => $row['email']];

                foreach ($form->fields as $field) {
                    if ($field->system_key === 'gender') {
                        continue;
                    }

                    $answer = $field->system_key === null
                        ? ($answers[$field->id] ?? null)
                        : ($row[$field->system_key] ?? null);
                    $answerRecords[] = [
                        'registration_id' => $registration->id,
                        'form_field_id' => $field->id,
                        'answer' => $answer === null ? null : json_encode($answer, JSON_THROW_ON_ERROR),
                        'created_at' => $registration->registered_at,
                        'updated_at' => $registration->registered_at,
                    ];

                    if (count($answerRecords) === 500) {
                        RegistrationAnswer::query()->insert($answerRecords);
                        $answerRecords = [];
                    }
                }
            }
        }

        if ($answerRecords !== []) {
            RegistrationAnswer::query()->insert($answerRecords);
        }

        usort($errors, fn (array $left, array $right): int => $left['row_number'] <=> $right['row_number']);

        return ['importable_rows' => $importableRows, 'errors' => $errors, 'registrations' => $registrations];
    }

    private function validateSharedAnswers(RegistrationForm $form, array $sharedAnswers): array
    {
        $fields = $form->fields->whereNull('system_key')->keyBy('id');
        if (count($sharedAnswers) !== $fields->count()) {
            throw ValidationException::withMessages([
                'shared_answers' => 'Provide one answer for each custom question on the current registration form.',
            ]);
        }

        Validator::make(['shared_answers' => $sharedAnswers], [
            'shared_answers.*' => ['required', 'array:form_field_id,answer'],
            'shared_answers.*.form_field_id' => ['required', 'integer', 'distinct'],
            'shared_answers.*.answer' => ['present'],
        ])->validate();

        $rules = [];
        $attributes = [];
        foreach ($sharedAnswers as $index => $entry) {
            $field = $fields->get((int) $entry['form_field_id']);
            if (! $field) {
                throw ValidationException::withMessages([
                    'shared_answers' => 'The registration form has changed. Reopen the importer and try again.',
                ]);
            }

            $key = "shared_answers.$index.answer";
            $attributes[$key] = $field->label;
            $rules[$key] = ['bail', $field->is_required ? 'required' : 'nullable', ...match ($field->type) {
                'short' => ['string', 'max:1000'],
                'paragraph' => ['string', 'max:5000'],
                'date' => ['string', 'date_format:Y-m-d'],
                'multiple', 'dropdown' => ['string', Rule::in($field->options->pluck('value')->all())],
                'checkboxes' => ['array', 'list'],
                default => throw ValidationException::withMessages(['shared_answers' => 'The registration form contains an unsupported question type.']),
            }];

            if ($field->type === 'checkboxes') {
                $attributes[$key.'.*'] = $field->label;
                $rules[$key.'.*'] = ['bail', 'required', 'string', Rule::in($field->options->pluck('value')->all())];
            }
        }

        Validator::make(['shared_answers' => $sharedAnswers], $rules, [], $attributes)->validate();

        return array_column($sharedAnswers, 'answer', 'form_field_id');
    }

    private function validateRows(array $rows): array
    {
        $errors = [];
        $candidates = [];
        $seenEmails = [];

        foreach ($rows as $index => $rawRow) {
            $rawRow = is_array($rawRow) ? $rawRow : [];
            $rowNumber = filter_var($rawRow['row_number'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2]]) ?: $index + 2;
            $firstName = is_string($rawRow['first_name'] ?? null) ? trim($rawRow['first_name']) : '';
            $lastName = is_string($rawRow['last_name'] ?? null) ? trim($rawRow['last_name']) : '';
            $email = is_string($rawRow['email'] ?? null) ? Str::lower(trim($rawRow['email'])) : '';

            $error = match (true) {
                $firstName === '' || $lastName === '' => 'Enter a first name and last name.',
                mb_strlen($firstName) > 255 || mb_strlen($lastName) > 255 => 'First and last names must be 255 characters or fewer.',
                strlen($email) > 254 || ! filter_var($email, FILTER_VALIDATE_EMAIL) => 'Enter a valid email address.',
                isset($seenEmails[$email]) => 'This email appears more than once in the CSV.',
                default => null,
            };

            if ($error !== null) {
                $errors[] = ['row_number' => $rowNumber, 'message' => $error];

                continue;
            }

            $seenEmails[$email] = true;
            $candidates[] = [
                'row_number' => $rowNumber,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $email,
            ];
        }

        return [$candidates, $errors];
    }

    private function findOrCreateAttendee(array $row, ?Attendee $existing): Attendee
    {
        if ($existing) {
            return Attendee::query()->lockForUpdate()->findOrFail($existing->id);
        }

        try {
            // A savepoint lets a concurrent insert lose cleanly on databases that abort on a unique violation.
            return DB::transaction(fn (): Attendee => Attendee::query()->create([
                'email_normalized' => $row['email'],
                'email' => $row['email'],
                'first_name' => $row['first_name'],
                'last_name' => $row['last_name'],
            ]));
        } catch (UniqueConstraintViolationException) {
            return Attendee::query()->where('email_normalized', $row['email'])->lockForUpdate()->firstOrFail();
        }
    }

    private function createRegistration(Event $event, RegistrationForm $form, Attendee $attendee): Registration
    {
        $now = now();

        return $event->registrations()->create([
            'registration_form_id' => $form->id,
            'attendee_id' => $attendee->id,
            'registration_code' => RegistrationIdentity::uniqueRegistrationCode(),
            'status' => 'confirmed',
            'source' => 'csv_import',
            'qr_token_hash' => hash('sha256', Str::random(64)),
            'registered_at' => $now,
            'confirmed_at' => $now,
        ])->setRelation('attendee', $attendee)->setRelation('event', $event);
    }

    private function notifyAttendees(array $registrations): array
    {
        $summary = ['queued' => 0, 'failed' => 0, 'disabled' => app()->environment('staging')];

        foreach ($registrations as ['registration' => $registration, 'recipient' => $recipient]) {
            try {
                event(new AttendeeRegistered($registration));
            } catch (Throwable $exception) {
                Log::warning('Imported attendee registration broadcast could not be dispatched.', [
                    'exception' => $exception::class,
                ]);
            }

            if ($summary['disabled']) {
                continue;
            }

            $emailLog = null;
            try {
                $mailable = new RegistrationConfirmation($registration);
                $emailLogs = app(OutboundEmailLogService::class);
                $emailLog = $emailLogs->createQueued(
                    $mailable,
                    $recipient,
                    'Your QR pass: '.$registration->event->title,
                    'registration_confirmation',
                    $registration->event_id,
                );

                Mail::to($recipient)->queue($mailable);
                $summary['queued']++;
            } catch (Throwable $exception) {
                app(OutboundEmailLogService::class)->markFailed($emailLog);
                $summary['failed']++;
                Log::warning('Imported attendee QR email could not be queued.', ['exception' => $exception::class]);
            }
        }

        return $summary;
    }
}
