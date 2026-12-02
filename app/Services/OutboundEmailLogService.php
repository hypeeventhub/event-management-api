<?php

namespace App\Services;

use App\Models\OutboundEmailLog;
use App\Models\ResendWebhookEvent;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class OutboundEmailLogService
{
    public function createQueued(
        Mailable $mailable,
        string $recipient,
        string $subject,
        string $emailType,
        ?int $eventId,
    ): ?OutboundEmailLog {
        if (config('mail.default') !== 'resend') {
            return null;
        }

        $trackingId = (string) Str::uuid();
        try {
            $log = OutboundEmailLog::query()->create([
                'tracking_id' => $trackingId,
                'event_id' => $eventId,
                'recipient' => Str::lower(trim($recipient)),
                'subject' => Str::limit($subject, 500, ''),
                'email_type' => $emailType,
                'status' => OutboundEmailLog::STATUS_QUEUED,
                'queued_at' => now(),
            ]);
        } catch (Throwable $exception) {
            Log::warning('Outbound email log could not be created.', [
                'exception' => $exception::class,
            ]);

            return null;
        }

        if (method_exists($mailable, 'setOutboundEmailTrackingId')) {
            $mailable->setOutboundEmailTrackingId($trackingId);
        }

        return $log;
    }

    public function markFailed(?OutboundEmailLog $log): void
    {
        if (! $log) {
            return;
        }

        try {
            OutboundEmailLog::query()
                ->whereKey($log->getKey())
                ->where('status', OutboundEmailLog::STATUS_QUEUED)
                ->update([
                    'status' => OutboundEmailLog::STATUS_FAILED,
                    'last_event_at' => now(),
                    'updated_at' => now(),
                ]);
        } catch (Throwable $exception) {
            Log::warning('Outbound email failure status could not be saved.', [
                'exception' => $exception::class,
            ]);
        }
    }

    public function markFailedByTrackingId(string $trackingId): void
    {
        try {
            OutboundEmailLog::query()
                ->where('tracking_id', $trackingId)
                ->where('status', OutboundEmailLog::STATUS_QUEUED)
                ->update([
                    'status' => OutboundEmailLog::STATUS_FAILED,
                    'last_event_at' => now(),
                    'updated_at' => now(),
                ]);
        } catch (Throwable $exception) {
            Log::warning('Outbound email failure status could not be saved.', [
                'exception' => $exception::class,
            ]);
        }
    }

    public function markSent(string $trackingId, string $resendEmailId): void
    {
        DB::transaction(function () use ($trackingId, $resendEmailId): void {
            $log = OutboundEmailLog::query()
                ->where('tracking_id', $trackingId)
                ->lockForUpdate()
                ->first();

            if (! $log) {
                return;
            }

            $log->resend_email_id = $resendEmailId;
            $log->sent_at ??= now();
            if (! $log->last_event_at) {
                $log->status = OutboundEmailLog::STATUS_SENT;
            }
            $log->save();

            $this->reconcilePendingEvents($log);
        });
    }

    public function recordProviderAccepted(
        string $resendEmailId,
        string $recipient,
        string $subject,
        string $emailType,
    ): void {
        DB::transaction(function () use ($resendEmailId, $recipient, $subject, $emailType): void {
            $log = OutboundEmailLog::query()->where('resend_email_id', $resendEmailId)->lockForUpdate()->first();

            if (! $log) {
                $log = OutboundEmailLog::query()->create([
                    'tracking_id' => (string) Str::uuid(),
                    'resend_email_id' => $resendEmailId,
                    'recipient' => Str::lower(trim($recipient)),
                    'subject' => Str::limit($subject, 500, ''),
                    'email_type' => $emailType,
                    'status' => OutboundEmailLog::STATUS_SENT,
                    'queued_at' => now(),
                    'sent_at' => now(),
                ]);
            } else {
                $log->sent_at ??= now();
                if ($log->status === OutboundEmailLog::STATUS_QUEUED) {
                    $log->status = OutboundEmailLog::STATUS_SENT;
                }
                $log->save();
            }

            $this->reconcilePendingEvents($log);
        });
    }

    public function recordWebhookEvent(
        string $providerEventId,
        string $resendEmailId,
        string $eventType,
        Carbon $occurredAt,
    ): bool {
        return DB::transaction(function () use ($providerEventId, $resendEmailId, $eventType, $occurredAt): bool {
            $inserted = DB::table('resend_webhook_events')->insertOrIgnore([
                'provider_event_id' => $providerEventId,
                'resend_email_id' => $resendEmailId,
                'event_type' => $eventType,
                'occurred_at' => $occurredAt,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($inserted === 0) {
                return false;
            }

            $event = ResendWebhookEvent::query()->where('provider_event_id', $providerEventId)->first();
            $log = OutboundEmailLog::query()->where('resend_email_id', $resendEmailId)->first();

            if ($event && $log) {
                $event->forceFill(['outbound_email_log_id' => $log->id])->save();
                $this->applyEventStatus($log, $eventType, $occurredAt);
            }

            return true;
        });
    }

    public function reconcilePendingEvents(OutboundEmailLog $log): void
    {
        if (blank($log->resend_email_id)) {
            return;
        }

        ResendWebhookEvent::query()
            ->where('resend_email_id', $log->resend_email_id)
            ->whereNull('outbound_email_log_id')
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get()
            ->each(function (ResendWebhookEvent $event) use ($log): void {
                $event->forceFill(['outbound_email_log_id' => $log->id])->save();
                $this->applyEventStatus($log, $event->event_type, $event->occurred_at);
            });
    }

    public function applyEventStatus(OutboundEmailLog $log, string $eventType, Carbon $occurredAt): void
    {
        $status = self::statusForEvent($eventType);
        if (! $status) {
            return;
        }

        if ($log->last_event_at && $occurredAt->lt($log->last_event_at)) {
            return;
        }

        $log->forceFill([
            'status' => $status,
            'last_event_at' => $occurredAt,
        ])->save();
    }

    public static function statusForEvent(string $eventType): ?string
    {
        $event = Str::after($eventType, 'email.');

        return match ($event) {
            'sent' => OutboundEmailLog::STATUS_SENT,
            'delivered' => OutboundEmailLog::STATUS_DELIVERED,
            'delivery_delayed' => OutboundEmailLog::STATUS_DELAYED,
            'bounced' => OutboundEmailLog::STATUS_BOUNCED,
            'complained' => OutboundEmailLog::STATUS_COMPLAINED,
            'opened' => OutboundEmailLog::STATUS_OPENED,
            'clicked' => OutboundEmailLog::STATUS_CLICKED,
            'suppressed' => OutboundEmailLog::STATUS_SUPPRESSED,
            'failed' => OutboundEmailLog::STATUS_FAILED,
            default => null,
        };
    }

    public static function typeForSubject(string $subject): ?string
    {
        return match (true) {
            Str::startsWith($subject, 'Your QR pass:') => 'registration_confirmation',
            Str::startsWith($subject, 'Invitation:') => 'event_invitation',
            Str::startsWith($subject, 'Reset Password Notification') => 'account_security',
            default => null,
        };
    }
}
