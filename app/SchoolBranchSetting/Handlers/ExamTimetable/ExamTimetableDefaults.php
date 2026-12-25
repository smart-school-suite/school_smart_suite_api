<?php

namespace App\SchoolBranchSetting\Handlers\ExamTimetable;

use App\Models\SchoolBranchSetting;

/**
 * The exam timetable defaults the workspace starts from: the exam length and
 * the hours of an exam day. The day must hold at least one exam of the
 * default length, whichever of the three is changed.
 */
final class ExamTimetableDefaults
{
    public const DURATION = 'examTimetable.session_duration';
    public const DAY_START = 'examTimetable.day_start';
    public const DAY_END = 'examTimetable.day_end';

    public static function value(string $schoolId, string $key): mixed
    {
        return SchoolBranchSetting::where('school_branch_id', $schoolId)
            ->whereHas('settingDefination', fn($query) => $query->where('key', $key))
            ->value('value');
    }

    public static function minutes(?string $time): ?int
    {
        if (!is_string($time) || !preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time, $match)) {
            return null;
        }
        return (int) $match[1] * 60 + (int) $match[2];
    }
}
