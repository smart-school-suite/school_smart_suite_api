<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role as SpatieRole;

/**
 * A Spatie role. System roles (is_system) are defined by SSS and shared by
 * every school; every other role belongs to one school branch.
 *
 * Spatie identifies a role by name and guard across the whole platform, so a
 * branch role gets an internal name that can't clash with another school's
 * (branch:{school_branch_id}:{uuid}). People see display_name.
 */
class Role extends SpatieRole
{
    use HasFactory, HasUuids;

    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $casts = [
        'is_system' => 'boolean',
    ];

    public static function internalNameFor(string $schoolBranchId): string
    {
        return 'branch:' . $schoolBranchId . ':' . Str::uuid()->toString();
    }

    /**
     * The roles a branch can see and assign: the system roles of the guard,
     * and the branch's own roles.
     */
    public function scopeAvailableToBranch(Builder $query, string $schoolBranchId, string $guard): Builder
    {
        return $query->where('guard_name', $guard)
            ->where(fn (Builder $q) => $q->where('is_system', true)
                ->orWhere('school_branch_id', $schoolBranchId));
    }

    public function scopeOwnedByBranch(Builder $query, string $schoolBranchId): Builder
    {
        return $query->where('is_system', false)->where('school_branch_id', $schoolBranchId);
    }

    public function label(): string
    {
        return $this->display_name ?: $this->name;
    }
}
