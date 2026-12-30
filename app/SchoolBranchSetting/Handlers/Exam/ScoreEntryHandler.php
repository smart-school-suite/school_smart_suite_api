<?php

namespace App\SchoolBranchSetting\Handlers\Exam;

use App\Exceptions\AppException;
use App\Models\SchoolBranchSetting;
use App\SchoolBranchSetting\Contracts\SettingUpdateHandler;
use App\Services\ExamEvaluation\ScoreEntry;
use Override;

/** "Who Enters Exam Scores": admin, teacher, both or by_level. */
class ScoreEntryHandler implements SettingUpdateHandler
{
    #[Override]
    public function handle(SchoolBranchSetting $setting, mixed $value, object $currentSchool, mixed $authAdmin): SchoolBranchSetting
    {
        if (! in_array($value, ScoreEntry::OPTIONS, true)) {
            throw new AppException(
                'Who Enters Exam Scores must be one of: ' . implode(', ', ScoreEntry::OPTIONS) . '.',
                400,
                'Invalid Choice',
                'Choose the school administration, the teachers, both, or by academic level.',
                'value'
            );
        }

        $setting->update(['value' => $value]);

        return $setting->fresh();
    }
}
