<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OutboundEmailLog extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_SENT = 'sent';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_DELAYED = 'delayed';

    public const STATUS_BOUNCED = 'bounced';

    public const STATUS_COMPLAINED = 'complained';

    public const STATUS_OPENED = 'opened';

    public const STATUS_CLICKED = 'clicked';

    public const STATUS_SUPPRESSED = 'suppressed';

    public const STATUS_FAILED = 'failed';

    public const STATUSES = [
        self::STATUS_QUEUED,
        self::STATUS_SENT,
        self::STATUS_DELIVERED,
        self::STATUS_DELAYED,
        self::STATUS_BOUNCED,
        self::STATUS_COMPLAINED,
        self::STATUS_OPENED,
        self::STATUS_CLICKED,
        self::STATUS_SUPPRESSED,
        self::STATUS_FAILED,
    ];

    protected $fillable = [
        'tracking_id',
        'resend_email_id',
        'event_id',
        'recipient',
        'subject',
        'email_type',
        'status',
        'queued_at',
        'sent_at',
        'last_event_at',
    ];

    protected function casts(): array
    {
        return [
            'queued_at' => 'datetime',
            'sent_at' => 'datetime',
            'last_event_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function webhookEvents(): HasMany
    {
        return $this->hasMany(ResendWebhookEvent::class);
    }
}
