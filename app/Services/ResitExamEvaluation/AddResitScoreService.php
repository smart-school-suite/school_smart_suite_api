<?php

namespace App\Services\ResitExamEvaluation;

use App\Exceptions\AppException;
use App\Models\ResitCandidates;
use App\Models\ResitMarks;
use App\Models\ResitResultPublication;
use App\Services\Notification\StudentNotifier;
use Illuminate\Support\Carbon;
use App\Models\Studentresit;
use App\Services\Resit\ResitEvaluationPolicy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AddResitScoreService
{
    public function __construct(private ResitEvaluationPolicy $policy) {}

    public function addStudentResitScores(array $payload, object $currentSchool): array
    {
        $scores = $payload["scores"] ?? [];
        $candidateId = $payload["candidate_id"] ?? null;

        if (empty($scores)) {
            throw new AppException(
                'No scores submitted.',
                400,
                'No Scores',
                'Please provide at least one course score to submit.',
                '/scores/exam'
            );
        }

        $result = DB::transaction(function () use ($payload, $scores, $candidateId, $currentSchool) {
            $candidate = ResitCandidates::where("school_branch_id", $currentSchool->id)
                ->with([
                    'resitExam.examType',
                    'resitExam.examGradeScale.schoolGradeScale.grade',
                    'resitExam.schoolYear.schoolSemester.semester',
                    'resitExam.schoolYear.specialty',
                    'resitScores',
                    'student'
                ])
                ->find($candidateId);

            if (!$candidate) {
                throw new AppException(
                    "The selected candidate could not be found.",
                    404,
                    "Candidate Not Found",
                    "Please verify that the selected candidate exists or has not been removed.",
                    "/candidates"
                );
            }

            if ($candidate->resitScores->isNotEmpty()) {
                throw new AppException(
                    "The Exam Candidate Already Assessed.",
                    400,
                    "Exam Candidate Already Assessed",
                    "The Exam Candidate Has Already Been Assessed. You Cannot Submit Scores Again.",
                    "/accessed-students"
                );
            }

            $resitExam = $candidate->resitExam;

            if (!$resitExam || !$resitExam->examType) {
                throw new AppException(
                    "Exam configuration or type missing.",
                    400,
                    "Invalid Exam Configuration",
                    "The exam or exam type assigned to this candidate is invalid.",
                    "/exams"
                );
            }

            $gradeScales = $resitExam->examGradeScale?->schoolGradeScale;

            if (!$gradeScales || $gradeScales->isEmpty()) {
                throw new AppException(
                    'Exam Grade Scale Not Configured',
                    404,
                    'Grade Scale Not Configured',
                    'The grade scale has been set for this exam, but has not been configured yet.',
                    "/grades-categories"
                );
            }

            $resitIds = collect($scores)->pluck("resit_id")->filter()->toArray();

            // Use withTrashed() so lookups succeed even if the record was previously soft-deleted
            $resits = Studentresit::withTrashed()
                ->where("school_branch_id", $currentSchool->id)
                ->whereIn("id", $resitIds)
                ->with("courses")
                ->withSum('studentResitTransactions as amount_paid_sum', 'amount')
                ->withCount('resitMark')
                ->get()
                ->keyBy('id');

            // "Only Evaluate Paid Resits": refuse the whole submission if any
            // of its resits is not paid for the attempt being scored.
            $unpaid = $this->policy->unpaid($resits->values(), $currentSchool->id);

            if ($unpaid->isNotEmpty()) {
                $courses = $unpaid
                    ->map(fn($resit) => trim(($resit->courses->course_code ?? '') . ' ' . ($resit->courses->course_title ?? '')) ?: 'A course')
                    ->implode(', ');

                throw new AppException(
                    "Resit evaluation refused: unpaid resits ({$courses}).",
                    400,
                    'Unpaid Resits',
                    "This school only evaluates paid resits. {$courses} " . ($unpaid->count() === 1 ? 'has' : 'have') . " not been paid for this attempt, so no scores were saved. Record the payment, or leave " . ($unpaid->count() === 1 ? 'it' : 'them') . " out and submit the other scores.",
                    "/resits"
                );
            }

            $now = now();
            $processedScores = [];

            foreach ($scores as $scoreItem) {
                $resitId = $scoreItem["resit_id"];
                $resitScoreValue = (float) $scoreItem["score"];

                $resit = $resits->get($resitId);

                if (!$resit) {
                    throw new AppException(
                        'Resit Record Not Found',
                        404,
                        'Invalid Resit Identification',
                        "The resit entry with ID {$resitId} could not be found.",
                        "/resits"
                    );
                }

                $this->validateScore($resitExam, $resitScoreValue);

                $resitGrade = $this->determineGrade($resitScoreValue, $gradeScales);

                if (!$resitGrade) {
                    throw new AppException(
                        'No matching grade found.',
                        400,
                        'Grade Not Matched',
                        "No grade scale range matches the submitted score of {$resitScoreValue}.",
                        "/grades-categories"
                    );
                }

                Log::debug("Resit Marks Payload", [
                    "school_branch_id" => $currentSchool->id,
                    "candidate_id" => $candidate->id,
                    "resit_id" => $resitId,
                    "resit_exam_id" => $resitExam->id,
                    "grade_id" => $resitGrade->id,
                    "score" => $resitScoreValue,
                    "created_at" => $now,
                    "updated_at" => $now,
                ]);

                $resitMark = ResitMarks::create([
                    "school_branch_id" => $currentSchool->id,
                    "candidate_id" => $candidate->id,
                    "resit_id" => $resitId,
                    "resit_exam_id" => $resitExam->id,
                    "grade_id" => $resitGrade->id,
                    "score" => $resitScoreValue,
                    "created_at" => $now,
                    "updated_at" => $now,
                ]);

                // The exam's own scores are left as they are: results apply
                // the resit when they are read (ResitResultOverlay).

                $isPassed = strtolower($resitGrade->result ?? '') === 'passed'
                    || strtolower($resitGrade->status ?? '') === 'passed';

                if ($isPassed) {
                    // Soft deletes the record (populates deleted_at column), keeping resit_id foreign key valid in resit_marks
                    $resit->delete();
                } else {
                    // Failed: the next attempt is paid for again. The status
                    // follows from the payments and the scores now recorded.
                    $resit->syncPaymentStatus();
                }

                $processedScores[] = $resitMark;
            }

            return [
                'message' => 'Resit scores submitted successfully.',
                'candidate_id' => $candidate->id,
                'total_processed' => count($processedScores),
            ];
        });

        $this->notifyIfReleased($candidateId, $currentSchool->id);

        return $result;
    }

    /**
     * The candidate was just evaluated (resit scores are submitted once). If
     * the resit results are already out (published before every candidate
     * was evaluated), the student is told now; otherwise they are told when
     * the results are published.
     */
    private function notifyIfReleased(string $candidateId, string $schoolBranchId): void
    {
        $candidate = ResitCandidates::where('school_branch_id', $schoolBranchId)->find($candidateId);
        $publishedAt = $candidate
            ? ResitResultPublication::where('school_branch_id', $schoolBranchId)
                ->where('resit_exam_id', $candidate->resit_exam_id)
                ->value('published_at')
            : null;

        if ($publishedAt && Carbon::parse($publishedAt)->lte(Carbon::now())) {
            app(StudentNotifier::class)->resitResultReady($candidate);
        }
    }

    private function validateScore(object $exam, float $score): void
    {
        if ($score < 0 || ($exam->max_score !== null && $score > $exam->max_score)) {
            throw new AppException(
                'Score exceeds maximum exam mark.',
                400,
                'Validation Error',
                "The entered score of {$score} is invalid. The maximum allowed mark is {$exam->max_score}.",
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
