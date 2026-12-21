<?php

namespace App\Services\Resit;

use App\Models\Exam\Exam;
use App\Models\Exam\ExamScore;
use App\Models\ResitMarks;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * A student's results with their resits taken into account, worked out when
 * results are read. Nothing is written: exam_scores keep the marks the
 * student got in the exam, resit_marks the marks they got in the resit.
 *
 * For each exam score (and the CA score of the same semester), the latest
 * resit mark of that course, from that exam, replaces its grade: the resit's
 * letter grade is converted to the grade of the same letter on the exam's
 * (or CA's) own grade scale. A student who failed Maths and English, then
 * passed Maths and failed English at the resit, sees the resit outcome of
 * both: Maths passed, English failed again.
 *
 * A score with a resit applied is a copy of the stored one with:
 *  - grade         the converted grade
 *  - originalGrade the grade the student got in the exam
 *  - resitMark     the resit mark the grade comes from
 * Its score stays the exam score. Copies can't be saved (see ExamScore).
 * Scores without a resit, or whose scale has no grade of the resit's letter,
 * are returned unchanged.
 */
class ResitResultOverlay
{
    /**
     * @param Collection<int, ExamScore> $scores
     * @param bool $publishedOnly only resits whose results are published (what students see)
     * @return Collection<int, ExamScore>
     */
    public function apply(Collection $scores, bool $publishedOnly = false): Collection
    {
        if ($scores->isEmpty()) {
            return $scores;
        }

        $models = new EloquentCollection($scores->values()->all());
        $models->loadMissing(['candidate', 'exam.examType', 'exam.examGradeScale.schoolGradeScale.grade', 'grade.grade']);

        // The exam each score's resits come from: the exam itself, or for a
        // CA score, the exam of the same academic year and semester.
        $finalExamOf = $this->finalExams($models->pluck('exam')->filter()->unique('id'));

        $marks = $this->latestMarks(
            array_values(array_unique(array_filter($finalExamOf))),
            $models->pluck('candidate.student_id')->filter()->unique()->values()->all(),
            $publishedOnly
        );

        if ($marks->isEmpty()) {
            return $scores;
        }

        return $scores->map(function (ExamScore $score) use ($finalExamOf, $marks) {
            $finalExamId = $finalExamOf[$score->exam_id] ?? null;
            $mark = $finalExamId
                ? $marks->get(self::key($finalExamId, $score->course_id, $score->candidate?->student_id))
                : null;
            $letter = $mark?->grade?->grade?->letter_grade;

            if (!$letter) {
                return $score;
            }

            $converted = $score->exam?->examGradeScale?->schoolGradeScale
                ?->first(fn($scale) => $scale->grade?->letter_grade === $letter);

            if (!$converted) {
                return $score;
            }

            $adjusted = clone $score;
            $adjusted->setRelation('originalGrade', $score->grade);
            $adjusted->setRelation('grade', $converted);
            $adjusted->setRelation('resitMark', $mark);

            return $adjusted;
        });
    }

    /** True when the score's grade comes from a resit. */
    public static function isAdjusted(ExamScore $score): bool
    {
        return $score->relationLoaded('resitMark') && $score->getRelation('resitMark') !== null;
    }

    /** @return array<string, string|null> exam id => id of the exam its resits come from */
    private function finalExams(Collection $exams): array
    {
        $map = [];
        $caExams = [];

        foreach ($exams as $exam) {
            $type = $exam->examType?->type;
            if ($type === 'exam') {
                $map[$exam->id] = $exam->id;
            } elseif ($type === 'ca') {
                $caExams[] = $exam;
            }
        }

        if ($caExams) {
            $finals = Exam::whereIn('school_year_id', collect($caExams)->pluck('school_year_id')->unique())
                ->whereHas('examType', fn($query) => $query->where('type', 'exam'))
                ->with('examType')
                ->get();

            foreach ($caExams as $ca) {
                $map[$ca->id] = $finals->first(fn($exam) => $exam->school_year_id === $ca->school_year_id
                    && $exam->school_branch_id === $ca->school_branch_id
                    && $exam->examType?->semester_id === $ca->examType?->semester_id)?->id;
            }
        }

        return $map;
    }

    /** @return Collection<string, ResitMarks> the latest mark by "exam|course|student" */
    private function latestMarks(array $examIds, array $studentIds, bool $publishedOnly): Collection
    {
        if (!$examIds || !$studentIds) {
            return collect();
        }

        return ResitMarks::query()
            ->whereHas('resit', fn($query) => $query->withTrashed()
                ->whereIn('exam_id', $examIds)
                ->whereIn('student_id', $studentIds))
            ->when($publishedOnly, fn($query) => $query->whereHas(
                'resitExam.resultPublication',
                fn($q) => $q->whereNotNull('published_at')->where('published_at', '<=', now())
            ))
            ->with(['resit' => fn($query) => $query->withTrashed(), 'grade.grade', 'resitExam.examType'])
            ->orderBy('created_at')
            ->orderBy('updated_at')
            ->get()
            ->keyBy(fn(ResitMarks $mark) => self::key($mark->resit?->exam_id, $mark->resit?->course_id, $mark->resit?->student_id));
    }

    private static function key(?string $examId, ?string $courseId, ?string $studentId): string
    {
        return "{$examId}|{$courseId}|{$studentId}";
    }
}
