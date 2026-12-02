<?php

namespace App\Http\Controllers;

use App\Services\OutboundEmailLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class AdminEmailLogController extends Controller
{
    private const PAGE_SIZE = 25;

    private const MAX_SCANNED_PER_REQUEST = 1000;

    private const MAX_SCANNED_PER_SEARCH = 10000;

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:254'],
            'period' => ['nullable', 'string', Rule::in(['15d', '30d', '90d', 'all'])],
            'status' => ['nullable', 'string', Rule::in([
                'all', 'sent', 'delivered', 'delayed', 'bounced', 'complained',
                'opened', 'clicked', 'suppressed', 'failed',
            ])],
            'after' => ['nullable', 'string', 'max:100'],
        ]);

        $apiKey = (string) config('services.resend.key');
        $sender = $this->normalizeAddress((string) config('mail.from.address'));
        if ($apiKey === '' || $sender === '') {
            return response()->json(['message' => 'Resend live logs are not configured on the API server.'], 503);
        }

        $search = Str::lower(trim((string) ($validated['search'] ?? '')));
        // A recipient search may need to pass many unrelated account emails before
        // reaching older matching Hype Event Hub messages.
        $scanLimit = $search === '' ? self::MAX_SCANNED_PER_REQUEST : self::MAX_SCANNED_PER_SEARCH;
        $statusFilter = $validated['status'] ?? 'all';
        $period = $validated['period'] ?? '15d';
        $cutoff = $period === 'all' ? null : now()->subDays((int) rtrim($period, 'd'))->startOfDay();

        try {
            $resend = \Resend::client($apiKey);
            $providerCursor = $validated['after'] ?? null;
            $scanCursor = $providerCursor;
            $lastReturnedCursor = $providerCursor;
            $providerHasMore = true;
            $reachedDateBoundary = false;
            $hasMoreMatches = false;
            $scanned = 0;
            $results = [];

            while ($providerHasMore && ! $reachedDateBoundary && $scanned < $scanLimit) {
                $options = ['limit' => min(100, $scanLimit - $scanned)];
                if ($scanCursor) {
                    $options['after'] = $scanCursor;
                }

                $providerPage = $resend->emails->list($options);
                $emails = is_array($providerPage->data ?? null) ? $providerPage->data : [];
                $providerHasMore = (bool) ($providerPage->has_more ?? false);

                if ($emails === []) {
                    $providerHasMore = false;
                    break;
                }

                foreach ($emails as $email) {
                    $emailId = $email->id ?? null;
                    if (! is_string($emailId) || $emailId === '' || strlen($emailId) > 100) {
                        continue;
                    }

                    $scanCursor = $emailId;
                    $scanned++;

                    $createdAtValue = $email->created_at ?? null;
                    if (! is_string($createdAtValue) || $createdAtValue === '') {
                        continue;
                    }

                    try {
                        $createdAt = Carbon::parse($createdAtValue);
                    } catch (Throwable) {
                        continue;
                    }

                    // Resend returns newest emails first, so older records cannot match a date filter.
                    if ($cutoff && $createdAt->lt($cutoff)) {
                        $reachedDateBoundary = true;
                        break;
                    }

                    $from = $this->normalizeAddress((string) ($email->from ?? ''));
                    $subject = is_string($email->subject ?? null) ? trim($email->subject) : '';
                    $emailType = OutboundEmailLogService::typeForSubject($subject);
                    $recipients = is_array($email->to ?? null) ? $email->to : [];

                    // Keep the existing app-only scope: exact sender, one recipient, known app subject.
                    if (
                        $from !== $sender || $emailType === null || count($recipients) !== 1
                        || ! is_string($recipients[0] ?? null)
                        || filter_var($recipients[0], FILTER_VALIDATE_EMAIL) === false
                    ) {
                        continue;
                    }

                    $recipient = Str::lower(trim($recipients[0]));
                    if ($search !== '' && ! Str::contains($recipient, $search)) {
                        continue;
                    }

                    $lastEvent = is_string($email->last_event ?? null) ? $email->last_event : 'sent';
                    $emailStatus = OutboundEmailLogService::statusForEvent(
                        Str::startsWith($lastEvent, 'email.') ? $lastEvent : 'email.'.$lastEvent,
                    ) ?? 'sent';

                    if ($statusFilter !== 'all' && $emailStatus !== $statusFilter) {
                        continue;
                    }

                    if (count($results) >= self::PAGE_SIZE) {
                        // Keep the cursor on the last returned row so this next matching row
                        // appears on the next page rather than being skipped.
                        $hasMoreMatches = true;
                        break 2;
                    }

                    $results[] = [
                        'id' => $emailId,
                        'recipient' => $recipient,
                        'subject' => $subject,
                        'email_type' => $emailType,
                        'status' => $emailStatus,
                        'event_title' => null,
                        'queued_at' => $createdAt->toISOString(),
                        'sent_at' => $createdAt->toISOString(),
                        'last_event_at' => null,
                    ];
                    $lastReturnedCursor = $emailId;
                }
            }

            $scanLimitReached = $scanned >= $scanLimit && $providerHasMore && ! $hasMoreMatches;
            $hasMore = $hasMoreMatches || $scanLimitReached || ($providerHasMore && ! $reachedDateBoundary);
            $nextCursor = $hasMoreMatches
                ? $lastReturnedCursor
                : ($hasMore ? $scanCursor : null);

            return response()->json([
                'data' => $results,
                'meta' => [
                    'next_cursor' => $nextCursor,
                    'has_more' => $hasMore,
                    'scan_limit_reached' => $scanLimitReached,
                    'scanned' => $scanned,
                    'source' => 'resend',
                    'checked_at' => now()->toISOString(),
                ],
            ]);
        } catch (Throwable $exception) {
            Log::warning('Live Resend email logs could not be fetched.', [
                'exception' => $exception::class,
            ]);

            return response()->json([
                'message' => 'Resend could not provide live email logs. Check the API key and Resend API availability.',
            ], 502);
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
