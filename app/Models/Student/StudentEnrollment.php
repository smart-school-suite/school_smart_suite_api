<?php

namespace App\Models\Student;

use App\Models\AcademicYear\SchoolAcademicYear;
use App\Models\Schoolbranches;
use App\Models\Specialty;
use App\Models\Student;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A student's enrolment at a school branch: where, in which academic year and
 * specialty, and how it stands.
 *
 * `students` holds who the student is. Each row here is one period of their
 * studies. Enrolments are never moved or rewritten: a transfer ends one
 * (`transferred`, with ended_at) and starts another, so everything recorded
 * under the old one keeps its branch.
 *
 * A student has at most one current enrolment (active or suspended); the
 * database enforces it through `current_student_id`.
 */
class StudentEnrollment extends Model
{
    use HasUuids;

    public const ACTIVE = 'active';
    public const TRANSFERRED = 'transferred';
    public const COMPLETED = 'completed';
    public const WITHDRAWN = 'withdrawn';
    public const SUSPENDED = 'suspended';

    public const STATUSES = [self::ACTIVE, self::TRANSFERRED, self::COMPLETED, self::WITHDRAWN, self::SUSPENDED];

    /** Still enrolled: the student belongs to the branch. The others have ended. */
    public const CURRENT = [self::ACTIVE, self::SUSPENDED];

    protected $table = 'student_enrollments';
    public $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'student_id',
        'school_branch_id',
        'school_academic_year_id',
        'specialty_id',
        'enrollment_status',
        'enrolled_at',
        'ended_at',
    ];

    protected $casts = [
        'enrolled_at' => 'datetime',
        'ended_at' => 'datetime',
    ];

    public function scopeCurrent(Builder $query): Builder
    {
        return $query->whereIn($query->qualifyColumn('enrollment_status'), self::CURRENT);
    }

    public function isCurrent(): bool
    {
        return in_array($this->enrollment_status, self::CURRENT, true);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function schoolBranch(): BelongsTo
    {
        return $this->belongsTo(Schoolbranches::class, 'school_branch_id');
    }

    public function specialty(): BelongsTo
    {
        return $this->belongsTo(Specialty::class);
    }

    public function schoolAcademicYear(): BelongsTo
    {
        return $this->belongsTo(SchoolAcademicYear::class, 'school_academic_year_id');
    }
}
