<?php

namespace App\Mail\Concerns;

use App\Services\OutboundEmailLogService;
use Illuminate\Mail\Mailables\Headers;
use Throwable;

trait TracksOutboundEmail
{
    private ?string $outboundEmailTrackingId = null;

    public function setOutboundEmailTrackingId(string $trackingId): static
    {
        $this->outboundEmailTrackingId = $trackingId;

        return $this;
    }

    public function headers(): Headers
    {
        return new Headers(text: $this->outboundEmailTrackingId
            ? ['X-Hype-Email-Log-ID' => $this->outboundEmailTrackingId]
            : []);
    }

    public function failed(Throwable $exception): void
    {
        if ($this->outboundEmailTrackingId) {
            app(OutboundEmailLogService::class)->markFailedByTrackingId($this->outboundEmailTrackingId);
        }
    }
}
