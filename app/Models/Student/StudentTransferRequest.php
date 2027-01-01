<?php

namespace App\Models\Student;

use App\Models\Schooladmin;
use App\Models\Schoolbranches;
use App\Models\Student;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A request from a student's branch to move them to another branch, of the
 * same school or another one. Approving it performs the transfer
 * (StudentEnrollmentService::transfer()); the request keeps who asked, who
 * decided, when and why.
 */
class StudentTransferRequest extends Model
{
    use HasUuids;

    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const CANCELLED = 'cancelled';

    public const STATUSES = [self::PENDING, self::APPROVED, self::REJECTED, self::CANCELLED];

    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'student_id',
        'from_enrollment_id',
        'from_school_branch_id',
        'to_school_branch_id',
        'status',
        'reason',
        'decision_note',
        'requested_by',
        'decided_by',
        'decided_at',
        'to_enrollment_id',
    ];

    protected $casts = [
        'decided_at' => 'datetime',
    ];

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function fromEnrollment(): BelongsTo
    {
        return $this->belongsTo(StudentEnrollment::class, 'from_enrollment_id');
    }

    public function toEnrollment(): BelongsTo
    {
        return $this->belongsTo(StudentEnrollment::class, 'to_enrollment_id');
    }

    public function fromSchoolBranch(): BelongsTo
    {
        return $this->belongsTo(Schoolbranches::class, 'from_school_branch_id');
    }

    public function toSchoolBranch(): BelongsTo
    {
        return $this->belongsTo(Schoolbranches::class, 'to_school_branch_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(Schooladmin::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(Schooladmin::class, 'decided_by');
    }
}
