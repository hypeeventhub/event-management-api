<?php

namespace App\Support;

use App\Models\Attendee;
use App\Models\Event;
use App\Models\Registration;
use Illuminate\Support\Str;

class RegistrationIdentity
{
    public static function hasDuplicateGroupRegistration(
        Event $event,
        Attendee $attendee,
        string $firstName,
        string $lastName,
        bool $forUpdate = false,
    ): bool {
        $groupEventCode = trim((string) $event->group_event_code);
        if ($groupEventCode === '' || $attendee->wasRecentlyCreated) {
            return false;
        }

        $normalizedFirstName = Str::lower(trim($firstName));
        $normalizedLastName = Str::lower(trim($lastName));
        $registrations = $attendee->registrations()
            ->where('status', 'confirmed')
            ->where('event_id', '!=', $event->id)
            ->whereHas('event', fn ($query) => $query->where('group_event_code', $groupEventCode));

        if ($forUpdate) {
            // Use current reads after the attendee lock, including registrations committed while waiting for it.
            $registrations->sharedLock();
        }

        return $registrations->with([
            'answers' => fn ($query) => $forUpdate ? $query->sharedLock() : $query,
            'answers.field' => fn ($query) => $forUpdate ? $query->sharedLock() : $query,
        ])->get()
            ->contains(function (Registration $registration) use ($attendee, $normalizedFirstName, $normalizedLastName): bool {
                $firstNameAnswer = $registration->answers
                    ->first(fn ($answer): bool => $answer->field?->system_key === 'first_name')?->answer;
                $lastNameAnswer = $registration->answers
                    ->first(fn ($answer): bool => $answer->field?->system_key === 'last_name')?->answer;

                $registeredFirstName = is_string($firstNameAnswer) ? $firstNameAnswer : $attendee->first_name;
                $registeredLastName = is_string($lastNameAnswer) ? $lastNameAnswer : $attendee->last_name;

                return Str::lower(trim($registeredFirstName)) === $normalizedFirstName
                    && Str::lower(trim($registeredLastName)) === $normalizedLastName;
            });
    }

    public static function uniqueRegistrationCode(): string
    {
        do {
            $code = 'REG-'.Str::upper(Str::random(10));
        } while (Registration::where('registration_code', $code)->exists());

        return $code;
    }
}
