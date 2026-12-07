<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One change to a role or to an administrator's roles or permissions.
 */
class RbacAuditLog extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'rbac_audit_logs';

    protected $fillable = [
        'school_branch_id',
        'action',
        'actor_type',
        'actor_id',
        'subject_type',
        'subject_id',
        'changes',
    ];

    protected $casts = [
        'changes' => 'array',
        'created_at' => 'datetime',
    ];
}
