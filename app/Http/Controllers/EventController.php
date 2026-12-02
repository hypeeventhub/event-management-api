<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreEventRequest;
use App\Mail\EventInvitation;
use App\Models\EmailInvitation;
use App\Models\Event;
use App\Models\Registration;
use App\Models\RegistrationForm;
use App\Models\VotingVote;
use App\Services\OutboundEmailLogService;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EventController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $now = now();

        $events = Event::query()
            ->where('created_by', $request->user()->id)
            ->where('ends_at', '>=', $now)
            ->with([
                'activeRegistrationForm.fields.options',
            ])
            ->withCount([
                'registrations',
                'acceptedCheckIns',
            ])
            ->orderBy('starts_at', 'asc')
            ->get()
            ->map(function ($event) use ($now) {
                $event->event_state =
                    $event->starts_at <= $now && $event->ends_at >= $now
                        ? 'ongoing'
                        : 'upcoming';

                return $event;
            });

        return response()->json([
            'data' => $events,
        ]);
    }

    public function history(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $events = Event::query()
            ->where('created_by', $request->user()->id)
            ->where('ends_at', '<', now())
            ->select(['id', 'slug', 'title', 'venue', 'meeting_url', 'capacity', 'starts_at', 'ends_at', 'timezone'])
            ->orderByDesc('ends_at')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 25));

        return response()->json([
            'data' => $events->getCollection()->map(fn (Event $event): array => [
                'slug' => $event->slug,
                'title' => $event->title,
                'location' => $event->venue ?: ($event->meeting_url ? 'Online event' : 'Venue pending'),
                'capacity' => $event->capacity,
                'starts_at' => $event->starts_at,
                'ends_at' => $event->ends_at,
                'timezone' => $event->timezone,
            ])->values(),
            'meta' => [
                'current_page' => $events->currentPage(),
                'last_page' => $events->lastPage(),
                'per_page' => $events->perPage(),
                'total' => $events->total(),
            ],
        ]);
    }

    public function scannerEvents(Request $request): JsonResponse
    {
        $now = now();
        $events = Event::query()
            ->where('status', 'published')
            ->where('starts_at', '<=', $now->copy()->addHours(48))
            ->where('ends_at', '>=', $now)
            ->when(
                $request->user()->isAdmin(),
                fn ($query) => $query->where('created_by', $request->user()->id),
            )
            ->select(['id', 'slug', 'title', 'venue', 'starts_at', 'ends_at', 'timezone', 'status'])
            ->withCount(['registrations', 'acceptedCheckIns'])
            ->orderBy('starts_at')
            ->get()
            ->filter(fn (Event $event): bool => $this->isScannerEventAvailable($event, $now))
            ->values();

        return response()->json(['data' => $events]);
    }

    public function store(StoreEventRequest $request): JsonResponse
    {
        $event = DB::transaction(function () use ($request): Event {
            $data = $this->normalizedEventData($request);
            $data['created_by'] = $request->user()->id;
            $data['slug'] = $this->uniqueHashedSlug();

            $event = Event::create($data);
            $form = $event->registrationForms()->create([
                'version' => 1,
                'title' => $event->title.' Registration',
                'description' => $event->description,
                'is_active' => true,
                'published_at' => $event->status === 'draft' ? null : now(),
            ]);

            foreach ($request->validated('registration_form') as $position => $fieldData) {
                $options = $fieldData['options'];
                unset($fieldData['options'], $fieldData['required']);

                $field = $form->fields()->create([
                    ...$fieldData,
                    'is_required' => $request->input("registration_form.$position.required"),
                    'position' => $position,
                ]);

                foreach ($options as $optionPosition => $option) {
                    $field->options()->create([
                        'label' => $option,
                        'value' => (Str::slug($option) ?: 'option').'-'.($optionPosition + 1),
                        'position' => $optionPosition,
                    ]);
                }
            }

            return $event;
        });

        return response()->json([
            'data' => $this->loadEvent($event),
            'message' => 'Event published successfully.',
        ], 201);
    }

    public function show(Request $request, Event $event): JsonResponse
    {
        $this->ensureOwner($request, $event);

        return response()->json(['data' => $this->loadEvent($event)]);
    }

    public function destroy(Request $request, Event $event): JsonResponse
    {
        $this->ensureOwner($request, $event);
        abort_unless($event->starts_at?->isFuture() ?? false, 422, 'Only upcoming events can be deleted.');

        $event->delete();

        return response()->json(['message' => 'Event deleted successfully.']);
    }

    public function update(StoreEventRequest $request, Event $event): JsonResponse
    {
        $this->ensureOwner($request, $event);

        DB::transaction(function () use ($request, $event): void {
            $event->update($this->normalizedEventData($request));
            $event->registrationForms()->update(['is_active' => false]);

            $form = $event->registrationForms()->create([
                'version' => ((int) $event->registrationForms()->max('version')) + 1,
                'title' => $event->title.' Registration',
                'description' => $event->description,
                'is_active' => true,
                'published_at' => $event->status === 'draft' ? null : now(),
            ]);

            $this->createFormFields($form, $request->validated('registration_form'));
        });

        return response()->json([
            'data' => $this->loadEvent($event->refresh()),
            'message' => 'Event updated successfully.',
        ]);
    }

    public function updateRegistrationAvailability(Request $request, Event $event): JsonResponse
    {
        $this->ensureOwner($request, $event);
        $validated = $request->validate([
            'is_open' => ['required', 'boolean'],
        ]);

        $event->update(['registration_is_open' => $validated['is_open']]);

        return response()->json([
            'data' => $this->loadEvent($event->refresh()),
            'message' => $event->registration_is_open
                ? 'Event registration is now open.'
                : 'Event registration is now closed.',
        ]);
    }

    public function registrations(Request $request, Event $event): JsonResponse
    {
        $this->ensureOwner($request, $event);

        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(['confirmed', 'cancelled', 'rejected'])],
            'check_in' => ['sometimes', Rule::in(['checked_in', 'not_checked_in'])],
            'sort_by' => ['sometimes', Rule::in(['registered_at', 'name', 'status'])],
            'sort_direction' => ['sometimes', Rule::in(['asc', 'desc'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $query = $event->registrations()
            ->with(['attendee', 'answers.field.options', 'checkIns', 'seatAssignment'])
            ->withExists(['votingVotes as has_voted'])
            ->when(isset($filters['status']), fn ($query) => $query->where('registrations.status', $filters['status']))
            ->when(isset($filters['check_in']), function ($query) use ($filters): void {
                $acceptedCheckIn = fn ($checkIns) => $checkIns->where('result', 'accepted');

                if ($filters['check_in'] === 'checked_in') {
                    $query->whereHas('checkIns', $acceptedCheckIn);
                } else {
                    $query->whereDoesntHave('checkIns', $acceptedCheckIn);
                }
            })
            ->when(! empty($filters['search']), function ($query) use ($filters): void {
                $terms = preg_split('/\s+/', trim($filters['search']), -1, PREG_SPLIT_NO_EMPTY);

                foreach ($terms as $term) {
                    $query->where(function ($query) use ($term): void {
                        $query->where('registrations.registration_code', 'like', "%{$term}%")
                            ->orWhereHas('attendee', function ($attendeeQuery) use ($term): void {
                                $attendeeQuery
                                    ->where('first_name', 'like', "%{$term}%")
                                    ->orWhere('last_name', 'like', "%{$term}%")
                                    ->orWhere('email', 'like', "%{$term}%");
                            });
                    });
                }
            });

        $sortBy = $filters['sort_by'] ?? 'registered_at';
        $sortDirection = $filters['sort_direction'] ?? 'desc';

        if ($sortBy === 'name') {
            $query->leftJoin('attendees as registration_attendees', 'registration_attendees.id', '=', 'registrations.attendee_id')
                ->select('registrations.*')
                ->orderBy('registration_attendees.first_name', $sortDirection)
                ->orderBy('registration_attendees.last_name', $sortDirection);
        } else {
            $query->orderBy("registrations.{$sortBy}", $sortDirection);
        }

        $registrations = $query
            ->orderBy('registrations.id', $sortDirection)
            ->paginate((int) ($filters['per_page'] ?? 50));

        $votingSubjects = $event->votingSubjects()
            ->orderBy('id')
            ->get(['id', 'title', 'mode', 'status']);
        $votesByRegistration = VotingVote::query()
            ->where('event_id', $event->id)
            ->whereIn('registration_id', $registrations->getCollection()->modelKeys())
            ->with('contestant:id,name')
            ->get(['registration_id', 'voting_subject_id', 'voting_contestant_id'])
            ->groupBy('registration_id');

        $registrations->getCollection()->each(function (Registration $registration) use ($votesByRegistration): void {
            $registration->setAttribute(
                'voting_activity',
                $votesByRegistration->get($registration->id, collect())
                    ->map(fn (VotingVote $vote): array => [
                        'subject_id' => $vote->voting_subject_id,
                        'nominee_name' => $vote->contestant?->name,
                    ])
                    ->values(),
            );
        });

        return response()->json([
            ...$registrations->toArray(),
            'all_total' => $event->registrations()->count(),
            'voting_subjects' => $votingSubjects,
        ]);
    }

    public function destroyRegistration(Request $request, Event $event, int $registrationId): JsonResponse
    {
        $this->ensureOwner($request, $event);

        DB::transaction(function () use ($event, $registrationId): void {
            $registration = $event->registrations()
                ->lockForUpdate()
                ->findOrFail($registrationId);

            // Foreign-key cascades remove only data tied to this event registration.
            // The attendee profile stays available for any other event registrations.
            $registration->delete();
        });

        return response()->json([
            'message' => 'The attendee registration was removed from this event.',
        ]);
    }

    public function updateRegistrationAnswers(Request $request, Event $event, int $registrationId): JsonResponse
    {
        $this->ensureOwner($request, $event);

        $registration = $event->registrations()
            ->with(['attendee', 'answers.field.options'])
            ->whereKey($registrationId)
            ->firstOrFail();

        $submitted = Validator::make($request->all(), [
            'answers' => ['required', 'array'],
            'answers.*.form_field_id' => ['required', 'integer', 'distinct'],
            'answers.*.answer' => ['present'],
        ])->validate()['answers'];

        $editableAnswers = $registration->answers
            ->filter(fn ($answer): bool => $answer->field?->system_key === null)
            ->keyBy('form_field_id');
        $submittedIds = collect($submitted)
            ->pluck('form_field_id')
            ->map(fn ($fieldId): int => (int) $fieldId)
            ->sort()
            ->values()
            ->all();
        $editableIds = $editableAnswers->keys()
            ->map(fn ($fieldId): int => (int) $fieldId)
            ->sort()
            ->values()
            ->all();

        if ($submittedIds !== $editableIds) {
            throw ValidationException::withMessages([
                'answers' => 'Only the registration’s custom form answers can be updated, and all custom answers must be included.',
            ]);
        }

        $rules = [
            'answers.*.form_field_id' => ['required', 'integer', 'distinct'],
        ];

        foreach ($submitted as $index => $item) {
            $savedAnswer = $editableAnswers->get((int) $item['form_field_id']);
            $field = $savedAnswer->field;
            $answerKey = "answers.$index.answer";
            $fieldRules = [$field->is_required ? 'required' : 'nullable'];

            switch ($field->type) {
                case 'short':
                    $fieldRules[] = 'string';
                    $fieldRules[] = 'max:1000';
                    break;
                case 'paragraph':
                    $fieldRules[] = 'string';
                    $fieldRules[] = 'max:5000';
                    break;
                case 'date':
                    $fieldRules[] = 'date_format:Y-m-d';
                    break;
                case 'multiple':
                case 'dropdown':
                    $fieldRules[] = 'string';
                    $fieldRules[] = Rule::in($field->options->pluck('value')->all());
                    break;
                case 'checkboxes':
                    $fieldRules[] = 'array';
                    $rules[$answerKey.'.*'] = [Rule::in($field->options->pluck('value')->all())];
                    break;
                default:
                    $fieldRules[] = 'prohibited';
                    break;
            }

            $rules[$answerKey] = $fieldRules;
        }

        $validated = Validator::make(['answers' => $submitted], $rules)->validate();

        $validatedAnswers = $validated['answers'] ?? [];

        DB::transaction(function () use ($editableAnswers, $validatedAnswers): void {
            foreach ($validatedAnswers as $item) {
                $editableAnswers->get((int) $item['form_field_id'])
                    ->update(['answer' => $item['answer']]);
            }
        });

        return response()->json([
            'data' => $registration->fresh()->load(['attendee', 'answers.field.options']),
            'message' => 'Registration answers updated successfully.',
        ]);
    }

    public function registrationExport(Request $request, Event $event): JsonResponse
    {
        $this->ensureOwner($request, $event);

        $registrations = $event->registrations()
            ->with(['attendee', 'answers.field', 'checkIns'])
            ->latest('registered_at')
            ->get();

        return response()->json(['data' => $registrations]);
    }

    public function sendInvitation(Request $request, Event $event): JsonResponse
    {
        $this->ensureOwner($request, $event);

        $emailInput = $request->input('emails', []);

        if (is_array($emailInput)) {
            $request->merge([
                'emails' => collect($emailInput)
                    ->map(fn ($email) => is_string($email) ? strtolower(trim($email)) : $email)
                    ->unique()
                    ->values()
                    ->all(),
            ]);
        }

        $validated = $request->validate([
            'emails' => ['required', 'array', 'min:1', 'max:100'],
            'emails.*' => ['required', 'string', 'email:rfc', 'max:255'],
        ]);
        $registrationUrl = rtrim((string) config('app.frontend_url'), '/').'/register/'.$event->slug;
        $invitations = collect();
        $qrPng = Builder::create()
            ->writer(new PngWriter)
            ->data($registrationUrl)
            ->encoding(new Encoding('UTF-8'))
            ->errorCorrectionLevel(ErrorCorrectionLevel::Medium)
            ->size(300)
            ->margin(12)
            ->roundBlockSizeMode(RoundBlockSizeMode::Margin)
            ->build()
            ->getString();

        foreach ($validated['emails'] as $email) {
            $invitation = $event->emailInvitations()->create([
                'email' => $email,
                'status' => 'failed',
            ]);

            $emailLog = null;
            try {
                $mailable = new EventInvitation($event, $registrationUrl, $qrPng);
                $emailLogs = app(OutboundEmailLogService::class);
                $emailLog = $emailLogs->createQueued(
                    $mailable,
                    $email,
                    'Invitation: '.$event->title,
                    'event_invitation',
                    $event->id,
                );

                Mail::to($email)->send($mailable);

                $invitation->update(['status' => 'sent']);
            } catch (\Throwable) {
                app(OutboundEmailLogService::class)->markFailed($emailLog);
                // The audit log intentionally stores only the delivery status.
            }

            $invitations->push($invitation->refresh());
        }

        $sentCount = $invitations->where('status', 'sent')->count();
        $failedCount = $invitations->where('status', 'failed')->count();

        return response()->json([
            'data' => $invitations->map(fn (EmailInvitation $invitation) => $this->invitationData($event, $invitation))->values(),
            'message' => $failedCount === 0
                ? ($sentCount === 1 ? 'Invitation sent successfully.' : "{$sentCount} invitations sent successfully.")
                : "{$sentCount} sent, {$failedCount} failed.",
            'sent_count' => $sentCount,
            'failed_count' => $failedCount,
            'registration_url' => $registrationUrl,
        ]);
    }

    public function invitations(Request $request, Event $event): JsonResponse
    {
        $this->ensureOwner($request, $event);

        $invitations = $event->emailInvitations()
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(fn (EmailInvitation $invitation) => $this->invitationData($event, $invitation));

        return response()->json(['data' => $invitations]);
    }

    public function checkIn(Request $request, Event $event): JsonResponse
    {
        if ($request->user()->isAdmin()) {
            $this->ensureOwner($request, $event);
        } else {
            abort_unless($this->isScannerEventAvailable($event), 404);
        }
        $validated = $request->validate([
            'registration_code' => ['required', 'string'],
            'gate' => ['nullable', 'string', 'max:100'],
            'device_id' => ['nullable', 'string', 'max:100'],
        ]);

        return DB::transaction(function () use ($event, $request, $validated): JsonResponse {
            $registration = Registration::query()
                ->where('event_id', $event->id)
                ->where('registration_code', $validated['registration_code'])
                ->where('status', 'confirmed')
                ->lockForUpdate()
                ->firstOrFail();

            $duplicate = $registration->checkIns()->where('result', 'accepted')->exists();
            $checkIn = $registration->checkIns()->create([
                'checked_in_by' => $request->user()->id,
                'checked_in_at' => now(),
                'gate' => $validated['gate'] ?? null,
                'device_id' => $validated['device_id'] ?? null,
                'result' => $duplicate ? 'duplicate' : 'accepted',
            ]);

            $relations = ['registration.attendee'];
            if ($event->seating_enabled) {
                $relations[] = 'registration.seatAssignment';
            }
            $checkIn->load($relations);

            return response()->json([
                'data' => $checkIn,
                'seating_enabled' => (bool) $event->seating_enabled,
                'message' => $duplicate ? 'Attendee was already checked in.' : 'Check-in accepted.',
            ], $duplicate ? 409 : 201);
        });
    }

    private function loadEvent(Event $event): Event
    {
        return $event->load(['activeRegistrationForm.fields.options'])
            ->loadCount(['registrations', 'acceptedCheckIns']);
    }

    private function createFormFields(RegistrationForm $form, array $fields): void
    {
        foreach ($fields as $position => $fieldData) {
            $options = $fieldData['options'];
            $required = $fieldData['required'];
            unset($fieldData['options'], $fieldData['required']);

            $field = $form->fields()->create([
                ...$fieldData,
                'is_required' => $required,
                'position' => $position,
            ]);

            foreach ($options as $optionPosition => $option) {
                $field->options()->create([
                    'label' => $option,
                    'value' => (Str::slug($option) ?: 'option').'-'.($optionPosition + 1),
                    'position' => $optionPosition,
                ]);
            }
        }
    }

    private function ensureOwner(Request $request, Event $event): void
    {
        abort_unless($event->created_by === $request->user()->id, 404);
    }

    private function isScannerEventAvailable(Event $event, ?Carbon $at = null): bool
    {
        if ($event->status !== 'published') {
            return false;
        }

        $at ??= now();
        $availableFrom = $event->starts_at
            ->copy()
            ->setTimezone($event->timezone)
            ->startOfDay()
            ->utc();

        return $at->greaterThanOrEqualTo($availableFrom)
            && $at->lessThanOrEqualTo($event->ends_at);
    }

    private function normalizedEventData(StoreEventRequest $request): array
    {
        $data = $request->safe()->except('registration_form');

        if (array_key_exists('group_event_code', $data)) {
            $data['group_event_code'] = filled($data['group_event_code'])
                ? Str::upper(trim($data['group_event_code']))
                : null;
        }

        foreach (['starts_at', 'ends_at', 'registration_opens_at', 'registration_closes_at'] as $field) {
            if (! empty($data[$field])) {
                $data[$field] = Carbon::parse($data[$field])->utc()->format('Y-m-d H:i:s');
            }
        }

        return $data;
    }

    private function invitationData(Event $event, EmailInvitation $invitation): array
    {
        return [
            'id' => $invitation->id,
            'email' => $invitation->email,
            'status' => $invitation->status,
            'created_at' => $invitation->created_at,
            'event' => [
                'slug' => $event->slug,
                'title' => $event->title,
            ],
        ];
    }

    private function uniqueHashedSlug(): string
    {
        do {
            $slug = hash('sha256', Str::random(64));
        } while (Event::withTrashed()->where('slug', $slug)->exists());

        return $slug;
    }
}
