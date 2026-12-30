<?php

namespace App\Services\ExamEvaluation;

use App\Exceptions\AppException;
use App\Models\Exam\Exam;
use App\Models\SchoolBranchSetting;
use App\Models\SettingDefination;

/**
 * Who enters CA and exam scores, from the exam settings:
 *
 *  - exam.score_entry "admin" (default): the school administration.
 *  - "teacher": the teachers, each for the courses they teach.
 *  - "both": either can add, change and remove them.
 *  - "by_level": each level follows exam.level_score_entry
 *    ([{ level_id, score_entry }]). A level without an entry is "admin".
 *
 * The level is that of the class that writes the exam. Resits are always
 * evaluated by the school administration.
 */
class ScoreEntry
{
    public const ENTRY = 'exam.score_entry';
    public const LEVEL_ENTRY = 'exam.level_score_entry';

    public const ADMIN = 'admin';
    public const TEACHER = 'teacher';
    public const BOTH = 'both';
    public const BY_LEVEL = 'by_level';

    public const OPTIONS = [self::ADMIN, self::TEACHER, self::BOTH, self::BY_LEVEL];
    public const LEVEL_OPTIONS = [self::ADMIN, self::TEACHER, self::BOTH];

    /** @var array<string, array> each branch's two settings, read once a request */
    private array $settings = [];

    /** admin, teacher or both. */
    public function forLevel(string $schoolBranchId, ?string $levelId): string
    {
        $settings = $this->settings[$schoolBranchId] ??= $this->read($schoolBranchId);
        $entry = $settings[self::ENTRY] ?? self::ADMIN;

        if ($entry === self::BY_LEVEL) {
            $levels = $settings[self::LEVEL_ENTRY] ?? [];
            $levels = is_string($levels) ? json_decode($levels, true) : $levels;
            $entry = collect(is_array($levels) ? $levels : [])->firstWhere('level_id', $levelId)['score_entry'] ?? self::ADMIN;
        }

        return in_array($entry, self::LEVEL_OPTIONS, true) ? $entry : self::ADMIN;
    }

    public function teachersMay(Exam $exam): bool
    {
        return $this->forExam($exam) !== self::ADMIN;
    }

    /** Refuses when this exam's scores are only for the teachers to enter. */
    public function assertAdminsMay(?Exam $exam): void
    {
        if ($exam && $this->forExam($exam) === self::TEACHER) {
            throw new AppException(
                'Teachers enter the scores of this level.',
                403,
                'Teachers Enter These Scores',
                'Your exam settings leave the scores of this level to the teachers. To enter or change them here too, set Who Enters Exam Scores to both.',
                '/settings'
            );
        }
    }

    private function forExam(Exam $exam): string
    {
        $exam->loadMissing('schoolYear.specialty');

        return $this->forLevel($exam->school_branch_id, $exam->schoolYear?->specialty?->level_id);
    }

    /** The branch's values, each falling back to the setting's default. */
    private function read(string $schoolBranchId): array
    {
        $keys = [self::ENTRY, self::LEVEL_ENTRY];
        $values = SettingDefination::whereIn('key', $keys)->pluck('default_value', 'key')
            ->map(fn ($value) => is_string($value) && json_validate($value) ? json_decode($value, true) : $value)
            ->all();

        SchoolBranchSetting::where('school_branch_id', $schoolBranchId)
            ->with('settingDefination:id,key')
            ->whereHas('settingDefination', fn ($query) => $query->whereIn('key', $keys))
            ->get()
            ->each(function ($setting) use (&$values) {
                $values[$setting->settingDefination->key] = $setting->value;
            });

        return $values;
    }
}
