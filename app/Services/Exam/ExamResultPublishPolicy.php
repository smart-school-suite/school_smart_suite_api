<?php

namespace App\Services\Exam;

use App\Exceptions\AppException;
use App\Models\Exam\Exam;
use App\Models\SchoolBranchSetting;
use App\Models\SettingDefination;

/**
 * When an exam's results may be published, from the exam setting
 * "Publish Results Before Every Candidate Is Evaluated"
 * (exam.publish_before_full_evaluation). Resit results follow the resit
 * setting of the same name (resit.publish_before_full_evaluation, RESIT_KEY;
 * ResitResultService).
 *
 *  - Off (the default): every candidate must be evaluated first.
 *  - On: the results can be published as soon as the exam has candidates,
 *    even if some or none of them are evaluated yet.
 *
 * Either way a student only ever sees a complete result: one not yet
 * evaluated sees nothing until their last mark is in, and is notified then
 * (StudentExamResult, CandidateResultService::record).
 */
class ExamResultPublishPolicy
{
    public const KEY = 'exam.publish_before_full_evaluation';

    public const RESIT_KEY = 'resit.publish_before_full_evaluation';

    public function allowsBeforeFullEvaluation(string $schoolBranchId, string $key = self::KEY): bool
    {
        // Read through the models so their json casts apply.
        $setting = SchoolBranchSetting::where('school_branch_id', $schoolBranchId)
            ->whereHas('settingDefination', fn ($query) => $query->where('key', $key))
            ->first();

        $value = $setting?->value ?? SettingDefination::where('key', $key)->first()?->default_value;

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public function allowsResitsBeforeFullEvaluation(string $schoolBranchId): bool
    {
        return $this->allowsBeforeFullEvaluation($schoolBranchId, self::RESIT_KEY);
    }

    /** { total, evaluated, not_evaluated } for the exam's candidates. */
    public static function progress(Exam $exam): array
    {
        $candidates = $exam->examCandidate;
        $evaluated = $candidates->filter(fn ($candidate) => $candidate->isEvaluated())->count();

        return ['total' => $candidates->count(), 'evaluated' => $evaluated, 'not_evaluated' => $candidates->count() - $evaluated];
    }

    public static function canPublish(array $progress, bool $beforeFullEvaluation): bool
    {
        return $progress['total'] > 0 && ($progress['not_evaluated'] === 0 || $beforeFullEvaluation);
    }

    /** Throws when the exam's results cannot be published yet. */
    public function ensureCanPublish(Exam $exam): void
    {
        $exam->loadMissing('examCandidate.examScores');
        $progress = self::progress($exam);

        if ($progress['total'] === 0) {
            throw new AppException(
                "This exam has no candidates.",
                409,
                "Nothing To Publish",
                "This exam has no candidates, so there are no results to publish.",
                null
            );
        }

        if ($progress['not_evaluated'] > 0 && !$this->allowsBeforeFullEvaluation($exam->school_branch_id)) {
            $remaining = $progress['not_evaluated'] === 1 ? '1 candidate has' : "{$progress['not_evaluated']} candidates have";
            throw new AppException(
                "Not every candidate has been evaluated.",
                409,
                "Not Ready To Publish",
                "{$remaining} not been evaluated yet. Evaluate every candidate before publishing, or turn on Publish Results Before Every Candidate Is Evaluated in the exam settings.",
                null
            );
        }
    }
}
