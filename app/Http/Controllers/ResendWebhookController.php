<?php

namespace App\Http\Controllers;

use App\Models\OutboundEmailLog;
use App\Services\OutboundEmailLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ResendWebhookController extends Controller
{
    public function __invoke(Request $request, OutboundEmailLogService $emailLogs): JsonResponse
    {
        $secret = (string) config('services.resend.webhook_secret');
        $apiKey = (string) config('services.resend.key');
        $rawBody = $request->getContent();

        if ($secret === '' || $apiKey === '' || $rawBody === '') {
            return response()->json(['message' => 'Webhook is not configured.'], 503);
        }

        try {
            $verified = \Resend::client($apiKey)->webhooks->verify($rawBody, [
                'id' => (string) $request->header('svix-id'),
                'timestamp' => (string) $request->header('svix-timestamp'),
                'signature' => (string) $request->header('svix-signature'),
            ], $secret);
        } catch (Throwable) {
            $verified = false;
        }

        if (! $verified) {
            return response()->json(['message' => 'Invalid webhook signature.'], 401);
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload) || ! is_array($payload['data'] ?? null)) {
            return response()->json(['message' => 'Invalid webhook payload.'], 400);
        }

        $providerEventId = $request->header('svix-id');
        $eventType = $payload['type'] ?? null;
        $resendEmailId = $payload['data']['email_id'] ?? null;
        $timestamp = $payload['created_at'] ?? $payload['data']['created_at'] ?? null;
        $from = $payload['data']['from'] ?? null;
        $subject = $payload['data']['subject'] ?? null;

        if (
            ! is_string($providerEventId) || strlen($providerEventId) > 120
            || ! is_string($eventType) || strlen($eventType) > 60
            || ! is_string($resendEmailId) || $resendEmailId === '' || strlen($resendEmailId) > 100
            || ! is_string($timestamp)
            || OutboundEmailLogService::statusForEvent($eventType) === null
        ) {
            return response()->json(['received' => true, 'ignored' => true]);
        }

        if (
            ! is_string($from) || ! is_string($subject)
            || $this->normalizeAddress($from) !== $this->normalizeAddress((string) config('mail.from.address'))
            || (OutboundEmailLogService::typeForSubject($subject) === null
                && ! OutboundEmailLog::query()->where('resend_email_id', $resendEmailId)->exists())
        ) {
            return response()->json(['received' => true, 'ignored' => true]);
        }

        try {
            $occurredAt = Carbon::parse($timestamp);
        } catch (Throwable) {
            return response()->json(['message' => 'Invalid webhook timestamp.'], 400);
        }

        try {
            $emailLogs->recordWebhookEvent($providerEventId, $resendEmailId, $eventType, $occurredAt);
        } catch (Throwable $exception) {
            Log::warning('Verified Resend webhook could not be recorded.', [
                'exception' => $exception::class,
            ]);

            return response()->json(['message' => 'Webhook could not be processed.'], 500);
        }

        return response()->json(['received' => true]);
    }

    private function normalizeAddress(string $value): string
    {
        if (preg_match('/<([^<>]+)>/', $value, $matches) === 1) {
            $value = $matches[1];
        }

        return Str::lower(trim($value));
    }
}
