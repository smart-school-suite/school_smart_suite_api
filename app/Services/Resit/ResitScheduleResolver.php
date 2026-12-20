<?php

namespace App\Services\Resit;

use App\Models\AcademicYear\SchoolAcademicYear;
use App\Models\SchoolBranchSetting;
use App\Models\SettingDefination;

/**
 * When a school holds its resits, from the resit settings:
 *
 *  - resit.schedule "end_of_semester" (default): each semester has its own
 *    resit (First Semester Resit, Second Semester Resit), created once that
 *    semester's exam has been evaluated.
 *  - resit.schedule "end_of_year": one End of Year Resit for the whole
 *    academic year, holding the courses failed in every semester. It is
 *    created once the exams of every semester, the last one included, have
 *    been evaluated.
 *  - resit.schedule "by_level": each level follows the timing set for it in
 *    resit.level_schedule ([{ level_id, schedule }]). A level without an
 *    entry holds its resits at the end of each semester.
 *
 * A branch without a setting row uses the setting's default. The level is
 * that of the specialty the academic year belongs to.
 */
class ResitScheduleResolver
{
    public const SCHEDULE = 'resit.schedule';
    public const LEVEL_SCHEDULE = 'resit.level_schedule';

    public const END_OF_SEMESTER = 'end_of_semester';
    public const END_OF_YEAR = 'end_of_year';
    public const BY_LEVEL = 'by_level';

    /** The values resit.schedule can take. */
    public const SCHEDULE_OPTIONS = [self::END_OF_SEMESTER, self::END_OF_YEAR, self::BY_LEVEL];

    /** The values a level can take in resit.level_schedule. */
    public const LEVEL_OPTIONS = [self::END_OF_SEMESTER, self::END_OF_YEAR];

    public function forSchoolYear(string $schoolBranchId, string $schoolYearId): string
    {
        $levelId = SchoolAcademicYear::with('specialty')->find($schoolYearId)?->specialty?->level_id;

        return $this->forLevel($schoolBranchId, $levelId);
    }

    /** end_of_semester or end_of_year, for a level of the branch. */
    public function forLevel(string $schoolBranchId, ?string $levelId): string
    {
        $settings = $this->settings($schoolBranchId);
        $schedule = $settings[self::SCHEDULE] ?? self::END_OF_SEMESTER;

        if ($schedule === self::END_OF_YEAR) {
            return self::END_OF_YEAR;
        }

        if ($schedule === self::BY_LEVEL && $levelId) {
            $entry = collect(self::levelEntries($settings[self::LEVEL_SCHEDULE] ?? []))
                ->first(fn($item) => ($item['level_id'] ?? null) === $levelId);

            if (($entry['schedule'] ?? null) === self::END_OF_YEAR) {
                return self::END_OF_YEAR;
            }
        }

        return self::END_OF_SEMESTER;
    }

    public function isEndOfYear(string $schoolBranchId, string $schoolYearId): bool
    {
        return $this->forSchoolYear($schoolBranchId, $schoolYearId) === self::END_OF_YEAR;
    }

    /** The entries of a saved level schedule (array or JSON string). */
    public static function levelEntries(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    /** The two resit schedule settings for the branch, each falling back to the setting's default. */
    private function settings(string $schoolBranchId): array
    {
        $keys = [self::SCHEDULE, self::LEVEL_SCHEDULE];

        $values = SettingDefination::whereIn('key', $keys)->pluck('default_value', 'key')
            ->map(fn($value) => is_string($value) && json_validate($value) ? json_decode($value, true) : $value)
            ->all();

        SchoolBranchSetting::where('school_branch_id', $schoolBranchId)
            ->with('settingDefination:id,key')
            ->whereHas('settingDefination', fn($query) => $query->whereIn('key', $keys))
            ->get()
            ->each(function ($setting) use (&$values) {
                $values[$setting->settingDefination->key] = $setting->value;
            });

        return $values;
    }
}
