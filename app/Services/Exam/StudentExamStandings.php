<?php

namespace App\Services\Exam;

use App\Exceptions\AppException;
use App\Models\Exam\Exam;
use App\Models\Exam\ExamCandidate;
use App\Models\Exam\ExamResultPublication;
use App\Models\Schooladmin;
use App\Models\Student;
use App\Services\ExamEvaluation\CandidateResultService;
use Carbon\Carbon;

/**
 * The class standings of one CA or exam, as the student app shows them
 * (GET exam-results/exams/{examId}/students/{studentId}/standings).
 *
 * Every candidate with scores is ranked by GPA, then total score. Students
 * with the same GPA and total share a position (1, 2, 2, 4). Each result is
 * worked out with the same rules as the student's own result page.
 *
 * Every student appears with their position, name, avatar and GPA; total
 * scores and pass/fail stay private, the student's own being in `me`. A student sees the standings of
 * an exam they sat, once its results are published; school admins of the
 * branch see them at any time.
 */
class StudentExamStandings
{
    public function __construct(private CandidateResultService $results) {}

    /**
     * {
     *   exam: { see StudentExamResult::describeExam },
     *   released, published_at, total_candidates,
     *   me: null | { position, tied, gpa, total_score, exam_status },
     *   standings: [{ position, tied, student_id, name, avatar_object_key, gpa, is_me }]
     * }
     * `standings` is empty and `me` null until the results are released.
     */
    public function get(object $currentSchool, string $examId, string $studentId, ?object $authUser): array
    {
        $isAdmin = $authUser instanceof Schooladmin && $authUser->school_branch_id === $currentSchool->id;
        if (!$isAdmin && !($authUser instanceof Student && $authUser->id === $studentId)) {
            $this->refuse("You can only view the standings of your own exams.");
        }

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

        $sat = ExamCandidate::where('school_branch_id', $currentSchool->id)
            ->where('exam_id', $exam->id)
            ->where('student_id', $studentId)
            ->exists();
        if (!$isAdmin && !$sat) {
            $this->refuse("You can only view the standings of exams you sat.");
        }

        $publishedAt = ExamResultPublication::where('school_branch_id', $currentSchool->id)
            ->where('exam_id', $exam->id)
            ->value('published_at');
        $released = $publishedAt !== null && Carbon::parse($publishedAt)->lte(Carbon::now());

        $ranked = ($released || $isAdmin) ? $this->rank($currentSchool, $exam) : [];
        $mine = collect($ranked)->firstWhere('student_id', $studentId);

        return [
            'exam' => StudentExamResult::describeExam($exam),
            'released' => $released,
            'published_at' => $publishedAt ? Carbon::parse($publishedAt)->toIso8601String() : null,
            'total_candidates' => count($ranked),
            'me' => $mine ? [
                'position' => $mine['position'],
                'tied' => $mine['tied'],
                'gpa' => $mine['gpa'],
                'total_score' => $mine['total_score'],
                'exam_status' => $mine['exam_status'],
            ] : null,
            'standings' => array_map(fn ($row) => [
                'position' => $row['position'],
                'tied' => $row['tied'],
                'student_id' => $row['student_id'],
                'name' => $row['name'],
                'avatar_object_key' => $row['avatar_object_key'],
                'gpa' => $row['gpa'],
                'is_me' => $row['student_id'] === $studentId,
            ], $ranked),
        ];
    }

    /** Candidates with scores, best first, each with a shared-on-ties position. */
    private function rank(object $currentSchool, Exam $exam): array
    {
        $passingGpa = $this->results->passingGpa($currentSchool->id);

        $rows = ExamCandidate::where('school_branch_id', $currentSchool->id)
            ->where('exam_id', $exam->id)
            ->with([
                'examScores.grade.grade',
                'examScores.course',
                'student:id,name,first_name,last_name',
                'student.currentAvatar',
            ])
            ->get()
            ->filter(fn ($candidate) => $candidate->student && $candidate->examScores->isNotEmpty())
            ->map(function ($candidate) use ($passingGpa) {
                $summary = CandidateResultService::summarise($candidate->examScores, $passingGpa);
                $student = $candidate->student;
                $name = trim((string) ($student->name ?: "{$student->first_name} {$student->last_name}"));

                return [
                    'student_id' => $student->id,
                    'name' => $name !== '' ? $name : 'Student',
                    'avatar_object_key' => $student->currentAvatar?->object_key,
                    'gpa' => (float) $summary['gpa'],
                    'total_score' => (float) $summary['total_score'],
                    'exam_status' => $summary['result'],
                ];
            })
            ->sort(fn ($a, $b) => [$b['gpa'], $b['total_score'], $a['name']] <=> [$a['gpa'], $a['total_score'], $b['name']])
            ->values()
            ->all();

        $key = fn ($row) => $row['gpa'] . '|' . $row['total_score'];
        $counts = array_count_values(array_map($key, $rows));
        $position = 0;
        foreach ($rows as $i => &$row) {
            if ($i === 0 || $key($row) !== $key($rows[$i - 1])) {
                $position = $i + 1;
            }
            $row['position'] = $position;
            $row['tied'] = $counts[$key($row)] > 1;
        }
        unset($row);

        return $rows;
    }

    private function refuse(string $description): never
    {
        throw new AppException("Not Allowed", 403, "Standings Not Available", $description, "/exams");
    }
}
