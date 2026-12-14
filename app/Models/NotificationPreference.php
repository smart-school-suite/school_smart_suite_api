<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A user's notification choice that differs from the default (on). */
class NotificationPreference extends Model
{
    use HasUuids;

    public const ALL = '*';

    protected $table = 'notification_preferences';

    protected $fillable = [
        'notifiable_type', 'notifiable_id', 'school_branch_id', 'channel', 'category', 'enabled',
    ];

    protected $casts = ['enabled' => 'boolean'];
}
