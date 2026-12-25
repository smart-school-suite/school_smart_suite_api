<?php

namespace App\SchoolBranchSetting\Handlers\ExamTimetable;

use App\Exceptions\AppException;
use App\Models\SchoolBranchSetting;
use App\SchoolBranchSetting\Contracts\SettingUpdateHandler;
use Override;

/** examTimetable.session_duration: 30 minutes to 8 hours, in steps of 15 minutes, within the exam day. */
class ExamSessionDurationHandler implements SettingUpdateHandler
{
    #[Override]
    public function handle(SchoolBranchSetting $setting, mixed $value, object $currentSchool, mixed $authAdmin): SchoolBranchSetting
    {
        $minutes = filter_var($value, FILTER_VALIDATE_INT);

        if ($minutes === false || $minutes < 30 || $minutes > 480 || $minutes % 15 !== 0) {
            throw new AppException(
                'The default exam length must be 30 to 480 minutes, in steps of 15.',
                400,
                'Invalid Exam Length',
                'Choose an exam length between 30 minutes and 8 hours, in steps of 15 minutes, for example 60, 90 or 120.',
                'value'
            );
        }

        $start = ExamTimetableDefaults::minutes(ExamTimetableDefaults::value($currentSchool->id, ExamTimetableDefaults::DAY_START));
        $end = ExamTimetableDefaults::minutes(ExamTimetableDefaults::value($currentSchool->id, ExamTimetableDefaults::DAY_END));

        if ($start !== null && $end !== null && $end - $start < $minutes) {
            throw new AppException(
                'The default exam length is longer than the exam day.',
                400,
                'Exam Longer Than The Day',
                'An exam of ' . $minutes . ' minutes does not fit between the exam day start and end. Lengthen the exam day first.',
                'value'
            );
        }

        $setting->update(['value' => $minutes]);

        return $setting->fresh();
    }
}
