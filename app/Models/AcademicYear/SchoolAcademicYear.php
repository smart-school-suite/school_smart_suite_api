<?php

namespace App\Models\AcademicYear;

use App\Models\Course\SemesterJointCourse;
use App\Models\Election\ElectionOfficeYear;
use App\Models\Exam\Exam;
use App\Models\FeeSchedule;
use App\Models\Promotion\PromotionRun;
use App\Models\ResitExam;
use App\Models\Schoolbranches;
use App\Models\SchoolSemester;
use App\Models\Specialty;
use App\Models\Student;
use App\Models\TuitionFees;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SchoolAcademicYear extends Model
{
    use HasUuids;
    protected $fillable = [
        'specialty_id',
        'school_branch_id',
        'system_academic_year_id',
        'start_date',
        'end_date',
    ];

    // Calendar dates: serialise as Y-m-d so they are not shifted into UTC timestamps.
    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
    ];

    protected $table = 'school_academic_years';

    /** Fields an activation depends on: they never change once one exists. */
    public const ACTIVATION_LOCKED_FIELDS = ['start_date', 'end_date', 'system_academic_year_id', 'specialty_id', 'school_branch_id'];

    /**
     * Last line of defence, whatever code path saves the year: once a student
     * account has been activated for it, its dates, school year, specialty
     * and branch can't change and it can't be deleted.
     */
    protected static function booted(): void
    {
        static::updating(function (SchoolAcademicYear $year) {
            if ($year->isDirty(self::ACTIVATION_LOCKED_FIELDS) && $year->activationUsages()->exists()) {
                throw new \App\Exceptions\AppException(
                    'Academic year is locked by student activations.',
                    409,
                    'Academic Year Locked',
                    'Student accounts were activated for this academic year. Activations last until the year ends, so its dates can no longer change.'
                );
            }
        });

        static::deleting(function (SchoolAcademicYear $year) {
            if ($year->activationUsages()->exists()) {
                throw new \App\Exceptions\AppException(
                    'Academic year is locked by student activations.',
                    409,
                    'Academic Year Locked',
                    'Student accounts were activated for this academic year, so it cannot be deleted.'
                );
            }
        });
    }

    // Stored as plain dates whatever the caller passes (string or Carbon).
    public function setStartDateAttribute($value): void
    {
        $this->attributes['start_date'] = $value ? \Carbon\Carbon::parse($value)->toDateString() : null;
    }

    public function setEndDateAttribute($value): void
    {
        $this->attributes['end_date'] = $value ? \Carbon\Carbon::parse($value)->toDateString() : null;
    }
    public $incrementing = false;
    public $keyType = 'string';

    public function tuitionFeeSchedule(): HasMany
    {
        return $this->hasMany(FeeSchedule::class, 'school_year_id');
    }
    public function resitExam(): HasMany
    {
        return $this->hasMany(ResitExam::class, 'school_year_id');
    }
    public function schoolSemester(): HasMany
    {
        return $this->hasMany(SchoolSemester::class, 'school_year_id');
    }

    public function systemAcademicYear(): BelongsTo
    {
        return $this->belongsTo(SystemAcademicYear::class, 'system_academic_year_id');
    }
    public function specialty(): BelongsTo
    {
        return $this->belongsTo(Specialty::class, 'specialty_id');
    }

    public function exam(): HasMany
    {
        return $this->hasMany(Exam::class, 'school_year_id');
    }

    public function promotionRun(): HasMany
    {
        return $this->hasMany(PromotionRun::class, 'school_year_id');
    }

    public function schoolBranch(): BelongsTo
    {
        return $this->belongsTo(Schoolbranches::class, 'school_branch_id');
    }

    public function tuitionFees(): HasMany
    {
        return $this->hasMany(TuitionFees::class, 'school_academic_year_id');
    }

    public function students(): HasMany
    {
        return $this->hasMany(Student::class, 'school_academic_year_id');
    }

    /** Student accounts activated for this academic year. */
    public function activationUsages(): HasMany
    {
        return $this->hasMany(\App\Models\ActivationCodeUsage::class, 'school_academic_year_id');
    }

    public function electionOfficeYears(): HasMany
    {
        return $this->hasMany(ElectionOfficeYear::class, 'school_academic_year_id');
    }
}
