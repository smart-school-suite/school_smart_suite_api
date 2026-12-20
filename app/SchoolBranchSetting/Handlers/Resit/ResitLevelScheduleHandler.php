<?php

namespace App\SchoolBranchSetting\Handlers\Resit;

use App\Exceptions\AppException;
use App\Models\SchoolBranchSetting;
use App\SchoolBranchSetting\Contracts\SettingUpdateHandler;
use App\Services\Level\SchoolLevels;
use App\Services\Resit\ResitScheduleResolver;
use Override;

/**
 * "Resit Timing by Academic Level": [{ level_id, schedule }], one entry per
 * level of the school's level system at most, each schedule end_of_semester
 * or end_of_year. Levels left out write their resits at the end of each
 * semester.
 */
class ResitLevelScheduleHandler implements SettingUpdateHandler
{
    #[Override]
    public function handle(
        SchoolBranchSetting $setting,
        mixed $value,
        object $currentSchool,
        mixed $authAdmin
    ): SchoolBranchSetting {
        if (!is_array($value) || !array_is_list($value)) {
            throw new AppException(
                "The resit timing by level must be a list of levels with their timing.",
                400,
                "Invalid Resit Timing Format",
                "Send a list of { level_id, schedule } entries.",
                "value"
            );
        }

        $knownLevelIds = app(SchoolLevels::class)->system($currentSchool->id)->pluck('id')->all();
        $seen = [];
        $entries = [];

        foreach ($value as $item) {
            $levelId = is_array($item) ? ($item['level_id'] ?? null) : null;
            $schedule = is_array($item) ? ($item['schedule'] ?? null) : null;

            if (!is_string($levelId) || $levelId === '' || !in_array($schedule, ResitScheduleResolver::LEVEL_OPTIONS, true)) {
                throw new AppException(
                    "Each level needs a level_id and a schedule of end_of_semester or end_of_year.",
                    400,
                    "Invalid Resit Timing",
                    "Choose, for each level, whether its resits are written at the end of each semester or at the end of the year.",
                    "value"
                );
            }

            if (!in_array($levelId, $knownLevelIds, true)) {
                throw new AppException(
                    "The level {$levelId} is not part of this school's level structure.",
                    400,
                    "Unknown Level",
                    "One or more selected levels are not part of this school's level structure.",
                    "value"
                );
            }

            if (isset($seen[$levelId])) {
                throw new AppException(
                    "A level is listed more than once.",
                    400,
                    "Duplicate Level",
                    "Each level can only have one resit timing.",
                    "value"
                );
            }

            $seen[$levelId] = true;
            $entries[] = ['level_id' => $levelId, 'schedule' => $schedule];
        }

        $setting->update(['value' => $entries]);

        return $setting->fresh();
    }
}
