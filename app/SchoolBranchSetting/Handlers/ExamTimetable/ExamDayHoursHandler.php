<?php

namespace App\SchoolBranchSetting\Handlers\ExamTimetable;

use App\Exceptions\AppException;
use App\Models\SchoolBranchSetting;
use App\SchoolBranchSetting\Contracts\SettingUpdateHandler;
use Override;

/**
 * examTimetable.day_start and examTimetable.day_end: 24-hour HH:MM times. The
 * day starts before it ends and holds at least one exam of the default length.
 */
class ExamDayHoursHandler implements SettingUpdateHandler
{
    #[Override]
    public function handle(SchoolBranchSetting $setting, mixed $value, object $currentSchool, mixed $authAdmin): SchoolBranchSetting
    {
        $time = is_string($value) ? trim($value) : '';

        if (ExamTimetableDefaults::minutes($time) === null) {
            throw new AppException(
                'The exam day time must be in HH:MM format.',
                400,
                'Invalid Time Format',
                'Enter the time in 24-hour HH:MM format, for example 08:00 or 17:30.',
                'value'
            );
        }

        $isStart = $setting->settingDefination?->key === ExamTimetableDefaults::DAY_START;
        $other = ExamTimetableDefaults::value($currentSchool->id, $isStart ? ExamTimetableDefaults::DAY_END : ExamTimetableDefaults::DAY_START);
        [$start, $end] = $isStart ? [$time, $other] : [$other, $time];

        if ($start && $end && $start >= $end) {
            throw new AppException(
                'The exam day must start before it ends.',
                400,
                'Invalid Exam Day Hours',
                "The start time ({$start}) must be earlier than the end time ({$end}).",
                'value'
            );
        }

        $duration = (int) ExamTimetableDefaults::value($currentSchool->id, ExamTimetableDefaults::DURATION);
        $length = ($start && $end) ? ExamTimetableDefaults::minutes($end) - ExamTimetableDefaults::minutes($start) : null;
        if ($duration > 0 && $length !== null && $length < $duration) {
            throw new AppException(
                'The exam day is shorter than the default exam length.',
                400,
                'Exam Day Too Short',
                "From {$start} to {$end} does not fit one exam of {$duration} minutes. Shorten the default exam length first.",
                'value'
            );
        }

        $setting->update(['value' => $time]);

        return $setting->fresh();
    }
}
