<?php

namespace App\Services\RBAC;

use App\Models\RbacAuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Records who changed roles and administrator access, and when. Call it
 * inside the transaction that makes the change, so the record and the change
 * are saved together or not at all.
 */
class RbacAuditService
{
    public const ROLE_CREATED = 'role.created';
    public const ROLE_UPDATED = 'role.updated';
    public const ROLE_DELETED = 'role.deleted';
    public const ROLE_PERMISSIONS_CHANGED = 'role.permissions_changed';
    public const ADMIN_ROLES_ASSIGNED = 'admin.roles_assigned';
    public const ADMIN_ROLES_REMOVED = 'admin.roles_removed';
    public const ADMIN_PERMISSIONS_GRANTED = 'admin.permissions_granted';
    public const ADMIN_PERMISSIONS_REVOKED = 'admin.permissions_revoked';

    public function record(string $action, ?Model $actor, ?string $schoolBranchId, Model $subject, array $changes): RbacAuditLog
    {
        return RbacAuditLog::query()->create([
            'school_branch_id' => $schoolBranchId,
            'action' => $action,
            'actor_type' => $actor?->getMorphClass(),
            'actor_id' => $actor?->getKey(),
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => (string) $subject->getKey(),
            'changes' => $changes,
        ]);
    }

    public function forBranch(string $schoolBranchId, array $filters = [], int $perPage = 50): LengthAwarePaginator
    {
        return RbacAuditLog::query()
            ->where('school_branch_id', $schoolBranchId)
            ->when($filters['action'] ?? null, fn ($q, $action) => $q->where('action', $action))
            ->when($filters['subject_id'] ?? null, fn ($q, $id) => $q->where('subject_id', $id))
            ->when($filters['actor_id'] ?? null, fn ($q, $id) => $q->where('actor_id', $id))
            ->orderByDesc('created_at')
            ->paginate(min(max($perPage, 1), 200));
    }
}
