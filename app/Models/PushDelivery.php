<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;

/** Whether one notification's push reached one device (see SendPushNotification). */
class PushDelivery extends Model
{
    use HasUuids, Prunable;

    public const PENDING = 'pending';
    public const SENDING = 'sending';
    public const SENT = 'sent';
    public const FAILED = 'failed';
    public const INVALID_TOKEN = 'invalid_token';
    public const SKIPPED = 'skipped';

    /** Done: never sent again. */
    public const FINAL = [self::SENT, self::FAILED, self::INVALID_TOKEN, self::SKIPPED];

    protected $table = 'push_deliveries';

    protected $fillable = [
        'notification_id', 'user_device_id', 'notifiable_type', 'notifiable_id',
        'school_branch_id', 'category', 'status', 'attempts', 'provider_message_id',
        'error_code', 'error_message', 'claimed_at', 'sent_at',
    ];

    /** Delivery records are for monitoring; a month is enough. */
    public function prunable()
    {
        return static::where('created_at', '<', now()->subDays(30));
    }

    protected $casts = [
        'claimed_at' => 'datetime',
        'sent_at' => 'datetime',
        'attempts' => 'integer',
    ];
}
