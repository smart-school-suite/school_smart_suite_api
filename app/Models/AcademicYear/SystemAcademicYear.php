<?php

namespace App\Models\AcademicYear;

use App\Models\Course\SemesterJointCourse;
use App\Models\Election\Election;
use App\Models\Election\ElectionOfficeYear;
use App\Models\ExamJointCourse\ExamJointCourse;
use App\Models\Graduation\GraduationBatch;
use App\Traits\GeneratesUuid;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SystemAcademicYear extends Model
{
    use GeneratesUuid;
    protected $fillable = [
        'name',
        'year_start',
        'year_end',
    ];

    /** An academic year runs from August to July: August is the first month of a new one. */
    public const SWITCH_MONTH = 8;

    protected $table = 'system_academic_years';

    /** The year_start of the academic year running on $date: 2026 from August 2026 to July 2027. */
    public static function currentStartYear(?CarbonInterface $date = null): int
    {
        $date ??= now();

        return $date->month >= self::SWITCH_MONTH ? $date->year : $date->year - 1;
    }

    /**
     * Creates the academic years the current date needs, and never removes
     * one (school academic years, courses, elections, graduations and their
     * data point to past years).
     *
     * Entering a new calendar year Y creates Y-(Y+1) and (Y+1)-(Y+2), as the
     * seeder always has: on 1 January 2027, 2027-2028 and 2028-2029. The
     * academic year still running (2026-2027 until July) is kept and, if
     * missing, created too.
     */
    public static function ensureYearsExist(?CarbonInterface $date = null): void
    {
        $date ??= now();

        foreach (range(self::currentStartYear($date), $date->year + 1) as $yearStart) {
            self::firstOrCreate(
                ['year_start' => $yearStart, 'year_end' => $yearStart + 1],
                ['name' => $yearStart . '-' . ($yearStart + 1)],
            );
        }
    }
    public $incrementing = false;
    public $keyType = 'string';

    public function semesterJointCourse(): HasMany
    {
        return $this->hasMany(SemesterJointCourse::class);
    }
    public function schoolAcademicYear(): HasMany
    {
        return $this->hasMany(SchoolAcademicYear::class, 'school_year_id');
    }
    public function examJointCourse(): HasMany
    {
        return $this->hasMany(ExamJointCourse::class);
    }
    public function election(): HasMany
    {
        return $this->hasMany(Election::class, "academic_year_id");
    }
    public function electionOfficeYears(): HasMany
    {
        return $this->hasMany(ElectionOfficeYear::class, "system_academic_year_id");
    }

    public function graduationBatch(): HasMany
    {
        return $this->hasMany(GraduationBatch::class, 'school_year_id');
    }
}
