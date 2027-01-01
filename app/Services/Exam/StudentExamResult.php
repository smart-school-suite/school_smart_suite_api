<?php

namespace App\Services\Exam;

use App\Exceptions\AppException;
use App\Models\Exam\Exam;
use App\Models\Exam\ExamCandidate;
use App\Models\Exam\ExamResultPublication;
use App\Models\Schooladmin;
use App\Models\Student;
use App\Services\ExamEvaluation\CandidateResultService;
use App\Services\Resit\ResitResultOverlay;
use Carbon\Carbon;

/**
 * One student's result in one CA or exam, as the student app shows it
 * (GET exam-results/exams/{examId}/students/{studentId}/results).
 *
 * A student sees only their own result, and only once it is published
 * (exam_result_publications.published_at has come). School admins see any
 * student's result at any time. Teachers are refused.
 *
 * The result is worked out from the candidate's recorded scores with the
 * same rules that store it in student_results, with the student's resits
 * applied (ResitResultOverlay): a course resat shows the resit outcome,
 * converted to this exam's grade scale, next to the original grade. Exam
 * and resit marks are both kept as recorded. A student sees a resit once
 * its results are published; school admins as soon as it is evaluated.
 * `original_result` is the result before resits, when any was applied.
 */
class StudentExamResult
{
    public function __construct(private CandidateResultService $results, private ResitResultOverlay $resits) {}

    /**
     * {
     *   exam: { exam_id, exam_name, exam_type, semester, level_name,
     *           specialty_name, start_date, end_date, max_score },
     *   released, published_at,
     *   result: null | { exam_status, gpa, passing_gpa, gpa_shortfall,
     *           total_score, max_total_score, courses, courses_passed,
     *           courses_failed, total_credits },
     *   courses: [{ course_id, course_code, course_title, credit, score,
     *           max_score, letter_grade, grade_points, grade_status,
     *           determinant, resit_result, resit_applied, original_letter_grade,
     *           original_grade_points, original_grade_status, resit_score,
     *           resit_exam_name }],
     *   original_result: null | { exam_status, gpa, courses_passed, courses_failed }
     * }
     * `result` is null and `courses` empty until the result is released, or
     * when the student has no scores in the exam.
     */
    public function get(object $currentSchool, string $examId, string $studentId, ?object $authUser): array
    {
        $this->authorise($authUser, $studentId, $currentSchool);

        $exam = Exam::where('school_branch_id', $currentSchool->id)
            ->with(['examType.semesters', 'schoolYear.specialty.level'])
            ->find($examId);

        if (!$exam) {
            throw new AppException(
                "Exam Not Found",
                404,
                "Exam Not Found",
                "The exam could not be found in this school branch. It may have been deleted.",
                "/exams"
            );
        }

        $publishedAt = ExamResultPublication::where('school_branch_id', $currentSchool->id)
            ->where('exam_id', $exam->id)
            ->value('published_at');
        $released = $publishedAt !== null && Carbon::parse($publishedAt)->lte(Carbon::now());
        $visible = $released || $authUser instanceof Schooladmin;

        $candidate = $visible
            ? ExamCandidate::where('school_branch_id', $currentSchool->id)
                ->where('exam_id', $exam->id)
                ->where('student_id', $studentId)
                ->with(['examScores.grade.grade', 'examScores.course'])
                ->first()
            : null;
        // A student never sees a result worked out from half their marks.
        $complete = $candidate && ($candidate->isEvaluated() || $authUser instanceof Schooladmin);
        $examScores = $complete ? $candidate->examScores : collect();
        $scores = $this->resits->apply($examScores, publishedOnly: !($authUser instanceof Schooladmin));
        $resitApplied = $scores->contains(fn($score) => ResitResultOverlay::isAdjusted($score));
        $passingGpa = $scores->isNotEmpty() ? $this->results->passingGpa($currentSchool->id) : null;
        $summary = $scores->isNotEmpty() ? CandidateResultService::summarise($scores, $passingGpa) : null;
        $original = $resitApplied ? CandidateResultService::summarise($examScores, $passingGpa) : null;
        $maxScore = $exam->max_score !== null ? (float) $exam->max_score : null;
        return [
            'exam' => self::describeExam($exam),
            'released' => $released,
            'published_at' => $publishedAt ? Carbon::parse($publishedAt)->toIso8601String() : null,
            'result' => $summary ? [
                'exam_status' => $summary['result'],
                'gpa' => $summary['gpa'],
                'passing_gpa' => $summary['passing_gpa'],
                'gpa_shortfall' => $summary['gpa_shortfall'],
                'total_score' => $summary['total_score'],
                'max_total_score' => $maxScore !== null ? round($maxScore * $summary['courses'], 2) : null,
                'courses' => $summary['courses'],
                'courses_passed' => $summary['courses_passed'],
                'courses_failed' => $summary['courses_failed'],
                'total_credits' => $summary['total_credits'],
            ] : null,
            'original_result' => $original ? [
                'exam_status' => $original['result'],
                'gpa' => $original['gpa'],
                'courses_passed' => $original['courses_passed'],
                'courses_failed' => $original['courses_failed'],
            ] : null,
            'courses' => $scores
                ->map(fn($score) => [
                    'course_id' => $score->course_id,
                    'course_code' => $score->course?->course_code,
                    'course_title' => $score->course?->course_title,
                    'credit' => $score->course?->credit !== null ? (float) $score->course->credit : null,
                    'score' => (float) $score->score,
                    'max_score' => $maxScore,
                    'letter_grade' => $score->grade?->grade?->letter_grade,
                    'grade_points' => $score->grade ? (float) $score->grade->grade_points : null,
                    'grade_status' => $score->grade?->result,
                    'determinant' => $score->grade?->performance,
                    'resit_result' => $score->grade?->resit_result,
                    ...self::resitDetails($score),
                ])
                ->sortBy('course_code')
                ->values()
                ->all(),
        ];
    }

    /** Whether a resit was applied to the course, and what the exam gave before it. */
    private static function resitDetails($score): array
    {
        if (!ResitResultOverlay::isAdjusted($score)) {
            return [
                'resit_applied' => false,
                'original_letter_grade' => null,
                'original_grade_points' => null,
                'original_grade_status' => null,
                'resit_score' => null,
                'resit_exam_name' => null,
            ];
        }

        $original = $score->getRelation('originalGrade');
        $mark = $score->getRelation('resitMark');

        return [
            'resit_applied' => true,
            'original_letter_grade' => $original?->grade?->letter_grade,
            'original_grade_points' => $original ? (float) $original->grade_points : null,
            'original_grade_status' => $original?->result,
            'resit_score' => $mark?->score !== null ? (float) $mark->score : null,
            'resit_exam_name' => $mark?->resitExam?->examType?->exam_name,
        ];
    }

    /**
     * The exam as the student app's result pages show it. Expects
     * examType.semesters and schoolYear.specialty.level to be loaded.
     */
    public static function describeExam(Exam $exam): array
    {
        $specialty = $exam->schoolYear?->specialty;

        return [
            'exam_id' => $exam->id,
            'exam_name' => $exam->examType?->exam_name ?? 'Unnamed Exam',
            'exam_type' => $exam->examType?->type,
            'semester' => $exam->examType?->semesters?->name,
            'level_name' => $specialty?->level?->name,
            'specialty_name' => $specialty?->specialty_name,
            'start_date' => $exam->start_date?->format('Y-m-d'),
            'end_date' => $exam->end_date?->format('Y-m-d'),
            'max_score' => $exam->max_score !== null ? (float) $exam->max_score : null,
        ];
    }

    /** A student may read only their own result; admins of the branch any. */
    private function authorise(?object $authUser, string $studentId, object $currentSchool): void
    {
        if ($authUser instanceof Student && $authUser->id === $studentId) {
            return;
        }
        if ($authUser instanceof Schooladmin && $authUser->school_branch_id === $currentSchool->id) {
            return;
        }

        throw new AppException(
            "Not Allowed",
            403,
            "Result Not Available",
            "You can only view your own exam results.",
            "/exams"
        );
    }
}
