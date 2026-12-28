<?php

namespace App\Models\Teacher;

use App\Models\Schoolbranches;
use App\Models\Teacher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A teacher working in a school branch. One row per teacher and branch: it
 * ends with left_at and is reopened when the teacher returns, keeping the
 * earlier periods in `history`.
 */
class TeacherSchoolBranch extends Model
{
    use HasUuids;

    protected $table = 'teacher_school_branches';
    public $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'teacher_id',
        'school_branch_id',
        'status',
        'joined_at',
        'left_at',
        'history',
    ];

    protected $casts = [
        'joined_at' => 'datetime',
        'left_at' => 'datetime',
        'history' => 'array',
    ];

    /** Teachers who still work in the branch. */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query->whereNull('teacher_school_branches.left_at');
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    public function schoolBranch(): BelongsTo
    {
        return $this->belongsTo(Schoolbranches::class, 'school_branch_id');
    }
}
