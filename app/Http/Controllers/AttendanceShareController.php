<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\EventAttendanceShareLink;
use App\Models\EventSeatAssignment;
use App\Models\Registration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AttendanceShareController extends Controller
{
    public function status(Request $request, Event $event): JsonResponse
    {
        $this->owner($request, $event);
        $link = $event->attendanceShareLink()->whereNull('revoked_at')->first();

        return response()->json(['data' => [
            'active' => $link !== null,
            'created_at' => $link?->created_at?->toISOString(),
        ]])->header('Cache-Control', 'no-store, private');
    }

    public function create(Request $request, Event $event): JsonResponse
    {
        $this->owner($request, $event);
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $tokenHash = hash('sha256', $token);

        $link = DB::transaction(function () use ($event, $request, $tokenHash): EventAttendanceShareLink {
            Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();

            return $event->attendanceShareLink()->updateOrCreate([], [
                'token_hash' => $tokenHash,
                'created_by' => $request->user()->id,
                'revoked_at' => null,
            ]);
        }, 3);

        return response()->json(['data' => [
            'token' => $token,
            'created_at' => $link->created_at->toISOString(),
        ]], 201)->withHeaders($this->privateHeaders());
    }

    public function revoke(Request $request, Event $event): JsonResponse
    {
        $this->owner($request, $event);
        $event->attendanceShareLink()->whereNull('revoked_at')->update(['revoked_at' => now()]);

        return response()->json(['data' => ['active' => false]])
            ->header('Cache-Control', 'no-store, private');
    }

    public function showPublic(Request $request, string $token): JsonResponse
    {
        $shareLink = $this->findShareLink($token);
        if (! $shareLink) {
            return $this->notFound();
        }

        $event = $shareLink->event;
        if (! $event) {
            return $this->notFound();
        }

        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'check_in' => ['sometimes', Rule::in(['all', 'checked_in', 'not_checked_in'])],
            'sort' => ['sometimes', Rule::in(['newest_registered', 'oldest_registered', 'name_az', 'name_za'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $sort = $filters['sort'] ?? 'newest_registered';
        $query = $event->registrations();
        if (in_array($sort, ['name_az', 'name_za'], true)) {
            $query->leftJoin('attendees as share_attendees', 'registrations.attendee_id', '=', 'share_attendees.id')
                ->select('registrations.*');
        }

        $query
            ->with(['attendee:id,first_name,last_name'])
            ->withExists(['checkIns as checked_in' => fn ($checkIns) => $checkIns->where('result', 'accepted')])
            ->when($event->seating_enabled, fn ($registrations) => $registrations->with('seatAssignment:id,registration_id,table_number,seat_number'))
            ->when(($filters['check_in'] ?? 'all') === 'checked_in', fn ($registrations) => $registrations
                ->whereHas('checkIns', fn ($checkIns) => $checkIns->where('result', 'accepted')))
            ->when(($filters['check_in'] ?? 'all') === 'not_checked_in', fn ($registrations) => $registrations
                ->whereDoesntHave('checkIns', fn ($checkIns) => $checkIns->where('result', 'accepted')))
            ->when(! empty($filters['search']), function ($registrations) use ($filters): void {
                $terms = preg_split('/\s+/', trim($filters['search']), -1, PREG_SPLIT_NO_EMPTY);

                foreach ($terms as $term) {
                    $registrations->whereHas('attendee', fn ($attendees) => $attendees
                        ->where('first_name', 'like', "%{$term}%")
                        ->orWhere('last_name', 'like', "%{$term}%"));
                }
            });

        match ($sort) {
            'oldest_registered' => $query->orderBy('registrations.registered_at')->orderBy('registrations.id'),
            'name_az' => $query->orderBy('share_attendees.first_name')->orderBy('share_attendees.last_name')->orderBy('registrations.id'),
            'name_za' => $query->orderByDesc('share_attendees.first_name')->orderByDesc('share_attendees.last_name')->orderByDesc('registrations.id'),
            default => $query->orderByDesc('registrations.registered_at')->orderByDesc('registrations.id'),
        };

        $registrations = $query->paginate((int) ($filters['per_page'] ?? 50));
        $rows = $registrations->getCollection()->map(function (Registration $registration) use ($event): array {
            $attendee = $registration->attendee;
            $row = [
                'form_key' => $this->registrationKey((int) $registration->id),
                'name' => trim(($attendee?->first_name ?? '').' '.($attendee?->last_name ?? '')),
                'status' => $registration->status,
                'checked_in' => (bool) $registration->checked_in,
            ];

            if ($event->seating_enabled) {
                $row['table_number'] = $registration->seatAssignment?->table_number;
                $row['seat_number'] = $registration->seatAssignment?->seat_number;
            }

            return $row;
        })->values();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'current_page' => $registrations->currentPage(),
                'last_page' => $registrations->lastPage(),
                'per_page' => $registrations->perPage(),
                'total' => $registrations->total(),
            ],
            'event' => [
                'title' => $event->title,
                'seating_enabled' => (bool) $event->seating_enabled,
                'table_count' => $event->seating_enabled ? $event->table_count : null,
                'seats_per_table' => $event->seating_enabled ? $event->seats_per_table : null,
            ],
        ])->withHeaders($this->privateHeaders());
    }

    public function answers(string $token, string $registrationKey): JsonResponse
    {
        $shareLink = $this->findShareLink($token);
        $event = $shareLink?->event;
        $registrationId = $this->registrationIdFromKey($registrationKey);
        if (! $event || $registrationId === null) {
            return $this->notFound();
        }

        $registration = $event->registrations()
            ->whereKey($registrationId)
            ->with(['attendee:id,first_name,last_name', 'answers.field.options'])
            ->first();
        if (! $registration) {
            return $this->notFound();
        }

        $answers = $registration->answers
            ->filter(fn ($answer): bool => $answer->field && $answer->field->system_key === null)
            ->sortBy(fn ($answer): int => (int) $answer->field->position)
            ->values()
            ->map(fn ($answer): array => [
                'label' => $answer->field->label,
                'description' => $answer->field->description,
                'required' => (bool) $answer->field->is_required,
                'answer' => $answer->answer,
                'options' => $answer->field->options
                    ->map(fn ($option): array => ['value' => $option->value, 'label' => $option->label])
                    ->values(),
            ]);

        return response()->json(['data' => [
            'name' => trim(($registration->attendee?->first_name ?? '').' '.($registration->attendee?->last_name ?? '')),
            'answers' => $answers,
        ]])->withHeaders($this->privateHeaders());
    }

    public function seating(Request $request, string $token): JsonResponse
    {
        $shareLink = $this->findShareLink($token);
        $event = $shareLink?->event;
        if (! $event || ! $event->seating_enabled) {
            return $this->notFound();
        }

        $validated = $request->validate([
            'table_number' => ['required', 'integer', 'min:1', 'max:'.$event->table_count],
        ]);
        $tableNumber = (int) $validated['table_number'];
        $assignments = EventSeatAssignment::query()
            ->where('event_id', $event->id)
            ->where('table_number', $tableNumber)
            ->with([
                'registration.attendee:id,first_name,last_name',
                'registration.checkIns' => fn ($checkIns) => $checkIns->where('result', 'accepted'),
            ])
            ->get(['id', 'registration_id', 'table_number', 'seat_number'])
            ->keyBy('seat_number');

        $seats = collect(range(1, (int) $event->seats_per_table))
            ->map(function (int $seatNumber) use ($assignments): array {
                $registration = $assignments->get($seatNumber)?->registration;
                $attendee = $registration?->attendee;

                return [
                    'seat_number' => $seatNumber,
                    'name' => $attendee ? trim($attendee->first_name.' '.$attendee->last_name) : null,
                    'checked_in' => $registration?->checkIns?->isNotEmpty() ?? false,
                ];
            });

        return response()->json(['data' => [
            'table_number' => $tableNumber,
            'seats' => $seats,
        ]])->withHeaders($this->privateHeaders());
    }

    private function findShareLink(string $token): ?EventAttendanceShareLink
    {
        return EventAttendanceShareLink::query()
            ->where('token_hash', hash('sha256', $token))
            ->whereNull('revoked_at')
            ->with('event')
            ->first();
    }

    private function registrationKey(int $registrationId): string
    {
        return rtrim(strtr(base64_encode(Crypt::encryptString((string) $registrationId)), '+/', '-_'), '=');
    }

    private function registrationIdFromKey(string $registrationKey): ?int
    {
        $encoded = strtr($registrationKey, '-_', '+/');
        $encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);
        $encrypted = base64_decode($encoded, true);
        if ($encrypted === false) {
            return null;
        }

        try {
            $registrationId = Crypt::decryptString($encrypted);

            return ctype_digit($registrationId) ? (int) $registrationId : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function owner(Request $request, Event $event): void
    {
        abort_unless($request->user()?->isAdmin() && (int) $event->created_by === (int) $request->user()->id, 404);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => 'Not Found'], 404)->withHeaders($this->privateHeaders());
    }

    private function privateHeaders(): array
    {
        return [
            'Cache-Control' => 'no-store, private, max-age=0',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        ];
    }
}
