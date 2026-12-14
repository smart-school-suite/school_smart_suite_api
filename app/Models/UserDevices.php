<?php

namespace App\Models;

use App\Traits\GeneratesUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A push token registered by one of a user's devices (student, teacher or
 * school admin). A token belongs to one user at a time: registering it for
 * another user moves it.
 */
class UserDevices extends Model
{
    use HasFactory, GeneratesUuid;

    protected $fillable = [
        'devicesable_id',
        'devicesable_type',
        'device_token',
        'provider',
        'device_id',
        'platform',
        'device_name',
        'device_model',
        'os_version',
        'app_version',
        'app_build',
        'school_branch_id',
        'last_used_at',
        'failure_count',
        'last_failed_at',
    ];

    /** The token is a credential for reaching the device: never serialise it. */
    protected $hidden = ['device_token'];

    protected $casts = [
        'last_used_at' => 'datetime',
        'last_failed_at' => 'datetime',
        'failure_count' => 'integer',
    ];

    public $incrementing = false;
    public $table = 'user_devices';
    public $keyType = 'string';

    public function deviceable()
    {
        return $this->morphTo(__FUNCTION__, 'devicesable_type', 'devicesable_id');
    }
}
