<?php

namespace App\Http\Controllers;

use App\Mail\RegistrationConfirmation;
use App\Models\Event;
use App\Services\OutboundEmailLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class EventRegistrationEmailController extends Controller
{
    public function resendConfirmation(Request $request, Event $event, string $registrationId): JsonResponse
    {
        abort_unless($event->created_by === $request->user()->id, 404);

        $id = filter_var($registrationId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 404);

        $registration = $event->registrations()->with('attendee')->find($id);
        abort_unless($registration, 404);

        if ($registration->status !== 'confirmed') {
            return response()->json(['message' => 'Only confirmed registrations can receive a QR pass.'], 409);
        }

        if (app()->environment('staging')) {
            return response()->json([
                'message' => 'Registration emails are disabled in staging.',
                'email_status' => 'disabled',
            ]);
        }

        $recipient = $registration->attendee?->email;
        if (blank($recipient)) {
            return response()->json(['message' => 'This registration has no saved email address.'], 422);
        }

        $registration->setRelation('event', $event);

        $emailLog = null;
        try {
            $mailable = new RegistrationConfirmation($registration);
            $emailLogs = app(OutboundEmailLogService::class);
            $emailLog = $emailLogs->createQueued(
                $mailable,
                $recipient,
                'Your QR pass: '.$event->title,
                'registration_confirmation',
                $event->id,
            );

            Mail::to($recipient)->queue($mailable);
        } catch (Throwable $exception) {
            app(OutboundEmailLogService::class)->markFailed($emailLog);
            Log::warning('Registration QR email resend could not be queued.', [
                'registration_id' => $registration->id,
                'exception' => $exception::class,
            ]);

            return response()->json(['message' => 'The QR email could not be queued. Please try again.'], 503);
        }

        return response()->json([
            'message' => 'QR email queued.',
            'email_status' => 'queued',
        ], 202);
    }
}
