<?php

namespace App\SchoolBranchSetting\Handlers\Resit;

use App\Exceptions\AppException;
use App\Models\SchoolBranchSetting;
use App\SchoolBranchSetting\Contracts\SettingUpdateHandler;
use App\Services\Resit\ResitScheduleResolver;
use Override;

/** "When Resits Are Written": end_of_semester, end_of_year or by_level. */
class ResitScheduleHandler implements SettingUpdateHandler
{
    #[Override]
    public function handle(
        SchoolBranchSetting $setting,
        mixed $value,
        object $currentSchool,
        mixed $authAdmin
    ): SchoolBranchSetting {
        if (!is_string($value) || !in_array($value, ResitScheduleResolver::SCHEDULE_OPTIONS, true)) {
            throw new AppException(
                "When Resits Are Written must be one of: " . implode(', ', ResitScheduleResolver::SCHEDULE_OPTIONS) . ".",
                400,
                "Invalid Resit Timing",
                "Choose whether resits are written at the end of each semester, at the end of the year, or by academic level.",
                "value"
            );
        }

        $setting->update(['value' => $value]);

        return $setting->fresh();
    }
}
