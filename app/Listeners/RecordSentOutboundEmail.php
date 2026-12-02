<?php

namespace App\Listeners;

use App\Services\OutboundEmailLogService;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class RecordSentOutboundEmail
{
    public function handle(MessageSent $event): void
    {
        $headers = $event->message->getHeaders();
        $trackingHeader = $headers->get('X-Hype-Email-Log-ID');
        $resendHeader = $headers->get('X-Resend-Email-ID');
        $trackingId = $trackingHeader?->getBodyAsString();
        $resendEmailId = $resendHeader?->getBodyAsString();

        if (! is_string($resendEmailId) || $resendEmailId === '') {
            return;
        }

        try {
            $emailLogs = app(OutboundEmailLogService::class);
            if (is_string($trackingId) && $trackingId !== '') {
                $emailLogs->markSent($trackingId, $resendEmailId);

                return;
            }

            if (config('mail.default') !== 'resend') {
                return;
            }

            $message = $event->message;
            $to = $message->getTo();
            $from = $message->getFrom();
            if (count($to) !== 1 || count($from) !== 1) {
                return;
            }

            $sender = Str::lower(trim($from[0]->getAddress()));
            if ($sender !== $this->normalizeAddress((string) config('mail.from.address'))) {
                return;
            }

            $subject = (string) $message->getSubject();
            $emailLogs->recordProviderAccepted(
                $resendEmailId,
                $to[0]->getAddress(),
                $subject,
                OutboundEmailLogService::typeForSubject($subject) ?? 'application_email',
            );
        } catch (Throwable $exception) {
            // Provider acceptance has already happened; don't fail/retry the mail job here.
            Log::warning('Resend email log could not be updated after send.', [
                'exception' => $exception::class,
            ]);
        }
    }

    private function normalizeAddress(string $value): string
    {
        if (preg_match('/<([^<>]+)>/', $value, $matches) === 1) {
            $value = $matches[1];
        }

        return Str::lower(trim($value));
    }
}
