<?php

namespace App\Services\ExamEvaluation;

use App\Exceptions\AppException;
use App\Jobs\Resit\SyncResitExamJob;
use App\Models\Exam\Exam;
use App\Models\Exam\ExamCandidate;
use App\Models\Exam\ExamScore;
use App\Models\Examtype;
use App\Models\GradeScale\SchoolGradeScale;
use App\Models\ResitExam;
use App\Services\Resit\ExamResits;
use Illuminate\Support\Collection;

/**
 * One candidate's mark in one course. A CA mark is stored as it is; an exam
 * mark is stored with the course's CA mark added, and graded on that total.
 */
class ExamMarks
{
    /** @var array<string, Collection> */
    private array $scales = [];

    public function __construct(private CandidateResultService $results, private ExamResits $resits) {}

    /** The CA whose marks count in an exam, or null. */
    public static function caOf(Exam $exam): ?Exam
    {
        return $exam->examType?->type === 'exam' ? self::sibling($exam, 'ca') : null;
    }

    /** The exam a CA counts in, or null when the school has not created it. */
    public static function examOf(Exam $ca): ?Exam
    {
        return $ca->examType?->type === 'ca' ? self::sibling($ca, 'exam') : null;
    }

    private static function sibling(Exam $exam, string $type): ?Exam
    {
        $types = Examtype::where('semester_id', $exam->examType->semester_id)->where('type', $type)->pluck('id');

        return Exam::where('school_branch_id', $exam->school_branch_id)
            ->where('school_year_id', $exam->school_year_id)
            ->whereIn('exam_type_id', $types)
            ->with('examType')
            ->first();
    }

    /** What a mark is out of: an exam leaves room for the CA in its maximum. */
    public static function maximum(Exam $exam, ?Exam $ca): float
    {
        $left = (float) $exam->max_score - (float) ($ca?->max_score ?? 0);

        return $left > 0 ? $left : (float) $exam->max_score;
    }

    /** The exam's grade scale, highest grade first. */
    public function scale(Exam|ResitExam $exam): Collection
    {
        if (! $exam->grades_category_id) {
            return collect();
        }

        return $this->scales[$exam->id] ??= SchoolGradeScale::where('school_branch_id', $exam->school_branch_id)
            ->where('grades_category_id', $exam->grades_category_id)
            ->with('grade')
            ->orderByDesc('minimum_score')
            ->get();
    }

    /**
     * The same scale for the teacher app:
     * [{ letter_grade, grade_points, minimum_score, maximum_score, result, resit_result, performance }].
     */
    public function grades(Exam|ResitExam $exam): array
    {
        return $this->scale($exam)->map(fn ($grade) => [
            'letter_grade' => $grade->grade?->letter_grade,
            ...$grade->only(['grade_points', 'minimum_score', 'maximum_score', 'result', 'resit_result', 'performance']),
        ])->values()->all();
    }

    /**
     * Adds or changes the mark. Expects the candidate locked, in a transaction.
     *
     * @param float|null $caMark the course's CA mark; null for a CA
     */
    public function put(Exam $exam, ExamCandidate $candidate, string $courseId, float $mark, ?float $caMark): void
    {
        $total = round($mark + ($caMark ?? 0), 2);
        $name = $candidate->student?->name ?: 'A student';
        if ($total > (float) $exam->max_score) {
            throw new AppException('MARK_TOO_HIGH', 422, 'Mark Too High', "{$name}: {$total} is more than the {$exam->max_score} this exam is out of.");
        }
        $grade = $this->scale($exam)->first(fn ($grade) => $total >= $grade->minimum_score && $total <= $grade->maximum_score)
            ?? throw new AppException('MARK_NOT_GRADED', 422, 'No Grade For This Mark', "{$name}: the grade scale of this exam has no grade for {$total}. Ask your school to complete it.");

        $score = ExamScore::where('candidate_id', $candidate->id)->where('course_id', $courseId)->first();
        $before = $score ? (float) $score->score : null;
        if ($score && $before === $total && $score->grade_id === $grade->id) {
            return;
        }
        $score ??= new ExamScore([
            'school_branch_id' => $exam->school_branch_id,
            'candidate_id' => $candidate->id,
            'course_id' => $courseId,
            'exam_id' => $exam->id,
        ]);
        $score->fill(['score' => $total, 'grade_id' => $grade->id])->save();

        if ($exam->examType?->type === 'exam') {
            $this->resits->sync($exam->school_branch_id, $exam->id, $candidate->student_id, $courseId, $grade->result === 'failed');
        } elseif ($before !== null) {
            $this->carryCa($exam, $candidate->student_id, $courseId, $before, $total);
        }
        $this->results->record($candidate, recount: $before === null);
    }

    public function remove(Exam $exam, ExamCandidate $candidate, string $courseId): void
    {
        $score = ExamScore::where('candidate_id', $candidate->id)->where('course_id', $courseId)->first();
        if (! $score) {
            return;
        }
        $final = self::examOf($exam);
        if ($final && $this->scoreOf($final, $candidate->student_id, $courseId)) {
            throw new AppException('CA_IN_USE', 409, 'Exam Mark Already Entered', ($candidate->student?->name ?: 'This student') . ' already has an exam mark that counts this CA mark. Remove the exam mark first, or change this one.');
        }

        $score->delete();
        if ($exam->examType?->type === 'exam') {
            $this->resits->sync($exam->school_branch_id, $exam->id, $candidate->student_id, $courseId, false);
        }
        $this->results->record($candidate, recount: true);
    }

    /** A changed CA mark changes the exam total it is part of: same exam mark, new total and grade. */
    public function carryCa(Exam $ca, string $studentId, string $courseId, float $before, float $after): void
    {
        $final = $before === $after ? null : self::examOf($ca);
        $score = $final ? $this->scoreOf($final, $studentId, $courseId) : null;
        if ($score) {
            $candidate = ExamCandidate::with('student')->lockForUpdate()->find($score->candidate_id);
            $this->put($final, $candidate, $courseId, round((float) $score->score - $before, 2), $after);
        }
    }

    /** Once every candidate has all their marks, the resit exam they lead to follows. */
    public function syncResitExam(Exam $exam): void
    {
        // A CA mark can change who fails the exam it counts in.
        $final = $exam->examType?->type === 'exam' ? $exam : self::examOf($exam);
        if ($final && self::everyoneIsEvaluated($final->id)) {
            SyncResitExamJob::dispatch($final->id, $final->school_branch_id)->afterCommit();
        }
    }

    public static function everyoneIsEvaluated(string $examId): bool
    {
        return ! ExamCandidate::where('exam_id', $examId)
            ->where(fn ($query) => $query->where('pending_courses', '>', 0)->orWhereDoesntHave('examScores'))
            ->exists();
    }

    private function scoreOf(Exam $exam, string $studentId, string $courseId): ?ExamScore
    {
        return ExamScore::where('exam_id', $exam->id)
            ->where('course_id', $courseId)
            ->whereHas('candidate', fn ($query) => $query->where('student_id', $studentId))
            ->first();
    }
}
