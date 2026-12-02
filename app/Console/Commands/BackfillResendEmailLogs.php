<?php

namespace App\Console\Commands;

use App\Models\OutboundEmailLog;
use App\Services\OutboundEmailLogService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

class BackfillResendEmailLogs extends Command
{
    protected $signature = 'resend:backfill-email-logs {--since= : Only import emails created on or after this date}';

    protected $description = 'Import identifiable Hype Event Hub email metadata from Resend.';

    public function handle(OutboundEmailLogService $emailLogs): int
    {
        $apiKey = (string) config('services.resend.key');
        $sender = $this->normalizeAddress((string) config('mail.from.address'));

        if ($apiKey === '' || $sender === '') {
            $this->error('Configure RESEND_API_KEY and MAIL_FROM_ADDRESS before running the backfill.');

            return self::FAILURE;
        }

        try {
            $since = $this->option('since') ? Carbon::parse((string) $this->option('since')) : null;
        } catch (Throwable) {
            $this->error('The --since value must be a valid date.');

            return self::FAILURE;
        }

        $resend = \Resend::client($apiKey);
        $cursor = null;
        $counts = ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];
        $stopAtCutoff = false;

        do {
            try {
                $options = ['limit' => 100];
                if ($cursor) {
                    $options['after'] = $cursor;
                }
                $page = $resend->emails->list($options);
            } catch (Throwable $exception) {
                $this->error('Resend API request failed ('.$exception::class.').');

                return self::FAILURE;
            }

            $emails = is_array($page->data ?? null) ? $page->data : [];
            foreach ($emails as $email) {
                $createdAtValue = $email->created_at ?? null;
                if (! is_string($createdAtValue) || $createdAtValue === '') {
                    $counts['skipped']++;
                    continue;
                }

                try {
                    $createdAt = Carbon::parse($createdAtValue);
                } catch (Throwable) {
                    $counts['skipped']++;
                    continue;
                }

                if ($since && $createdAt->lt($since)) {
                    $stopAtCutoff = true;
                    break;
                }

                $emailId = $email->id ?? null;
                $from = $this->normalizeAddress((string) ($email->from ?? ''));
                $subject = is_string($email->subject ?? null) ? trim($email->subject) : '';
                $recipients = is_array($email->to ?? null) ? $email->to : [];
                $emailType = $this->emailTypeForSubject($subject);

                if (
                    ! is_string($emailId) || $emailId === '' || strlen($emailId) > 100
                    || $from !== $sender || $emailType === null || count($recipients) !== 1
                    || ! is_string($recipients[0]) || filter_var($recipients[0], FILTER_VALIDATE_EMAIL) === false
                ) {
                    $counts['skipped']++;
                    continue;
                }

                try {
                    $status = $this->statusFromLastEvent((string) ($email->last_event ?? ''));
                    $existing = OutboundEmailLog::query()->where('resend_email_id', $emailId)->first();

                    if ($existing) {
                        $existing->forceFill([
                            'recipient' => Str::lower(trim($recipients[0])),
                            'subject' => Str::limit($subject, 500, ''),
                            'email_type' => $emailType,
                            'status' => $status,
                            'sent_at' => $existing->sent_at ?? $createdAt,
                            'last_event_at' => now(),
                        ])->save();
                        $log = $existing;
                        $counts['updated']++;
                    } else {
                        $log = OutboundEmailLog::query()->create([
                            'tracking_id' => (string) Str::uuid(),
                            'resend_email_id' => $emailId,
                            'recipient' => Str::lower(trim($recipients[0])),
                            'subject' => Str::limit($subject, 500, ''),
                            'email_type' => $emailType,
                            'status' => $status,
                            'queued_at' => $createdAt,
                            'sent_at' => $createdAt,
                            'last_event_at' => now(),
                        ]);
                        $counts['imported']++;
                    }

                    $emailLogs->reconcilePendingEvents($log);
                } catch (Throwable) {
                    $counts['failed']++;
                }
            }

            $last = end($emails);
            $cursor = is_object($last) && is_string($last->id ?? null) ? $last->id : null;
        } while (! $stopAtCutoff && (bool) ($page->has_more ?? false) && $cursor);

        $this->info(sprintf(
            'Email log backfill complete. Imported: %d; updated: %d; skipped: %d; failed: %d.',
            $counts['imported'],
            $counts['updated'],
            $counts['skipped'],
            $counts['failed'],
        ));

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function normalizeAddress(string $value): string
    {
        if (preg_match('/<([^<>]+)>/', $value, $matches) === 1) {
            $value = $matches[1];
        }

        return Str::lower(trim($value));
    }

    private function emailTypeForSubject(string $subject): ?string
    {
        return OutboundEmailLogService::typeForSubject($subject);
    }

    private function statusFromLastEvent(string $lastEvent): string
    {
        $eventType = Str::startsWith($lastEvent, 'email.') ? $lastEvent : 'email.'.$lastEvent;

        return OutboundEmailLogService::statusForEvent($eventType) ?? OutboundEmailLog::STATUS_SENT;
    }
}
