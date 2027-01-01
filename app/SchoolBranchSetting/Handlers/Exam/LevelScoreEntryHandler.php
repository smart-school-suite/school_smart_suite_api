<?php

namespace App\SchoolBranchSetting\Handlers\Exam;

use App\Exceptions\AppException;
use App\Models\SchoolBranchSetting;
use App\SchoolBranchSetting\Contracts\SettingUpdateHandler;
use App\Services\ExamEvaluation\ScoreEntry;
use App\Services\Level\SchoolLevels;
use Override;

/** "Score Entry by Academic Level": [{ level_id, score_entry }], each level once: admin, teacher or both. */
class LevelScoreEntryHandler implements SettingUpdateHandler
{
    #[Override]
    public function handle(SchoolBranchSetting $setting, mixed $value, object $currentSchool, mixed $authAdmin): SchoolBranchSetting
    {
        $items = is_array($value) && array_is_list($value) ? $value : [null];
        $levels = app(SchoolLevels::class)->system($currentSchool->id)->pluck('id')->all();
        $entries = [];

        foreach ($items as $item) {
            $levelId = is_array($item) ? ($item['level_id'] ?? null) : null;
            $entry = is_array($item) ? ($item['score_entry'] ?? null) : null;

            if (! in_array($levelId, $levels, true) || ! in_array($entry, ScoreEntry::LEVEL_OPTIONS, true) || isset($entries[$levelId])) {
                throw new AppException(
                    'Send a list of { level_id, score_entry }: each of the school\'s levels once, with admin, teacher or both.',
                    400,
                    'Invalid Score Entry',
                    'Choose, for each level of your school, who enters its scores: the school administration, the teachers, or both.',
                    'value'
                );
            }
            $entries[$levelId] = ['level_id' => $levelId, 'score_entry' => $entry];
        }

        $setting->update(['value' => array_values($entries)]);

        return $setting->fresh();
    }
}
