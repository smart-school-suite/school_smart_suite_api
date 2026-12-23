<?php

namespace App\Services\ResitExamEvaluation;

use App\Exceptions\AppException;
use App\Models\ResitCandidates;
use App\Models\ResitMarks;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class UpdateResitScoreService
{
    public function updateStudentResitScores(array $payload, object $currentSchool): array
    {
        $scores = $payload["scores"] ?? [];
        $candidateId = $payload["candidate_id"] ?? null;

        if (empty($scores)) {
            throw new AppException(
                'No scores submitted for update.',
                400,
                'No Scores Submitted',
                'Please select or enter at least one score entry to update.',
                '/scores/exam'
            );
        }

        return DB::transaction(function () use ($scores, $candidateId, $currentSchool) {
            $candidate = ResitCandidates::where("school_branch_id", $currentSchool->id)
                ->with([
                    'resitExam.examType',
                    'resitExam.examGradeScale.schoolGradeScale.grade',
                    'student'
                ])
                ->find($candidateId);

            if (!$candidate) {
                throw new AppException(
                    "The selected candidate record was not found.",
                    404,
                    "Candidate Record Not Found",
                    "The requested candidate record could not be found. Please refresh and try again.",
                    "/candidates"
                );
            }

            $resitExam = $candidate->resitExam;

            if (!$resitExam || !$resitExam->examType) {
                throw new AppException(
                    "Exam configuration or type missing.",
                    400,
                    "Invalid Exam Setup",
                    "The exam assigned to this candidate is missing required type or configuration settings.",
                    "/exams"
                );
            }

            $gradeScales = $resitExam->examGradeScale?->schoolGradeScale;

            if (!$gradeScales || $gradeScales->isEmpty()) {
                throw new AppException(
                    'Exam Grade Scale Not Configured',
                    404,
                    'Grade Scale Missing',
                    'A grade scale is linked to this exam but its grading ranges have not been set up yet.',
                    "/grades-categories"
                );
            }

            $scoreIds = collect($scores)->pluck("score_id")->filter()->toArray();

            $existingResitMarks = ResitMarks::where("school_branch_id", $currentSchool->id)
                ->where("candidate_id", $candidate->id)
                ->whereIn("id", $scoreIds)
                ->with(['resit' => function ($query) {
                    $query->withTrashed();
                }])
                ->get()
                ->keyBy('id');

            $now = now();
            $updatedScores = [];

            foreach ($scores as $scoreItem) {
                $scoreId = $scoreItem["score_id"];
                $newScoreValue = (float) $scoreItem["score"];

                /** @var ResitMarks|null $resitMark */
                $resitMark = $existingResitMarks->get($scoreId);

                if (!$resitMark) {
                    throw new AppException(
                        'Resit Score Record Not Found',
                        404,
                        'Score Entry Not Found',
                        'One or more score entries could not be matched with our records. Please reload the page and try again.',
                        "/resits"
                    );
                }

                $this->validateScore($resitExam, $newScoreValue);

                $newResitGrade = $this->determineGrade($newScoreValue, $gradeScales);

                if (!$newResitGrade) {
                    throw new AppException(
                        'No matching grade found.',
                        400,
                        'Out of Grading Range',
                        "The score {$newScoreValue} does not fall within any configured grade scale range for this exam.",
                        "/grades-categories"
                    );
                }

                $resitMark->update([
                    "grade_id" => $newResitGrade->id,
                    "score" => $newScoreValue,
                    "updated_at" => $now,
                ]);

                $resit = $resitMark->resit;

                // The exam's own scores are left as they are: results apply
                // the resit when they are read (ResitResultOverlay).
                if ($resit) {
                    $isPassed = strtolower($newResitGrade->result ?? '') === 'passed'
                        || strtolower($newResitGrade->status ?? '') === 'passed';

                    if ($isPassed) {
                        $resit->delete();
                    } else {
                        if ($resit->trashed()) {
                            $resit->restore();
                        }

                        // Failed: the next attempt is paid for again. The
                        // status follows from the payments and the scores.
                        $resit->syncPaymentStatus();
                    }
                }
                $updatedScores[] = $resitMark;
            }

            return [
                'message' => 'Resit scores updated successfully.',
                'candidate_id' => $candidate->id,
                'total_updated' => count($updatedScores),
            ];
        });
    }

    private function validateScore(object $exam, float $score): void
    {
        if ($score < 0 || ($exam->max_score !== null && $score > $exam->max_score)) {
            throw new AppException(
                'Score exceeds maximum exam mark.',
                400,
                'Invalid Score Value',
                "The score {$score} is out of bounds. Please provide a score between 0 and {$exam->max_score}.",
                "/exam"
            );
        }
    }

    private function determineGrade(float $score, Collection $gradeScales): ?object
    {
        foreach ($gradeScales as $gradeScale) {
            if ($score >= $gradeScale->minimum_score && $score <= $gradeScale->maximum_score) {
                return $gradeScale;
            }
        }

        return null;
    }
}
