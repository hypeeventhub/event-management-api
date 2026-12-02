<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ResendWebhookEvent extends Model
{
    protected $fillable = [
        'provider_event_id',
        'resend_email_id',
        'outbound_email_log_id',
        'event_type',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime'];
    }

    public function emailLog(): BelongsTo
    {
        return $this->belongsTo(OutboundEmailLog::class, 'outbound_email_log_id');
    }
}
