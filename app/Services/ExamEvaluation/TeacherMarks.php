<?php

namespace App\Services\ExamEvaluation;

use App\Exceptions\AppException;
use App\Models\Courses;
use App\Models\Exam\Exam;
use App\Models\Exam\ExamCandidate;
use App\Models\Exam\ExamResultPublication;
use App\Models\Exam\ExamScore;
use App\Models\Teacher;
use App\Services\Semester\TeacherSemesters;
use App\Services\Teacher\TeacherLessons;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The marks a teacher gives in a CA or exam: one sheet per course, with every
 * candidate of the class. Only for the courses they teach that class, and only
 * where the school lets teachers enter scores (ScoreEntry).
 */
class TeacherMarks
{
    public function __construct(
        private TeacherSemesters $semesters,
        private TeacherLessons $lessons,
        private ScoreEntry $entry,
        private ExamMarks $marks,
    ) {}

    /**
     * Whether the teacher can enter marks in the exam now, and if not, why:
     * 'school' (the administration enters them), 'not_started' (only with
     * sss.marks_wait_for_exam_start on), 'no_grades' (no grade scale), 'no_ca' (the CA is not created), 'published' (students
     * have the results).
     *
     * @return array{can_enter: bool, reason: ?string}
     */
    public function state(Exam $exam): array
    {
        $ca = ExamMarks::caOf($exam);
        // A CA mark is part of the exam's total, so the exam's results close it too.
        $published = ExamResultPublication::whereIn('exam_id', array_filter([$exam->id, ExamMarks::examOf($exam)?->id]))
            ->where('published_at', '<=', now())
            ->exists();

        $reason = match (true) {
            ! $this->entry->teachersMay($exam) => 'school',
            $published => 'published',
            config('sss.marks_wait_for_exam_start') && $exam->start_date && $exam->start_date->toDateString() > now()->toDateString() => 'not_started',
            $this->marks->scale($exam)->isEmpty() => 'no_grades',
            $exam->examType?->type === 'exam' && ! $ca => 'no_ca',
            default => null,
        };

        return ['can_enter' => $reason === null, 'reason' => $reason];
    }

    /**
     * How many candidates each exam has, and how many have a mark in each course.
     *
     * @return array{candidates: Collection, marked: Collection} [exam id => n], ["exam|course" => n]
     */
    public static function progress(Collection $examIds): array
    {
        return [
            'candidates' => ExamCandidate::whereIn('exam_id', $examIds)->selectRaw('exam_id, COUNT(*) as total')->groupBy('exam_id')->pluck('total', 'exam_id'),
            'marked' => ExamScore::whereIn('exam_id', $examIds)
                ->selectRaw('exam_id, course_id, COUNT(DISTINCT candidate_id) as total')
                ->groupBy('exam_id', 'course_id')->toBase()->get()
                ->mapWithKeys(fn ($row) => ["{$row->exam_id}|{$row->course_id}" => (int) $row->total]),
        ];
    }

    /**
     * {
     *   exam_id, exam_name, exam_kind, class, course, entry: { can_enter, reason },
     *   max_mark, ca_max (null for a CA), total_max,
     *   grades: [{ letter_grade, grade_points, minimum_score, maximum_score, result, resit_result, performance }],
     *   candidates: [{ candidate_id, name, matricule, ca_mark, mark }]
     * }
     * Grades are for the total: the mark, plus the CA mark in an exam.
     */
    public function sheet(Teacher $teacher, string $examId, string $courseId): array
    {
        [$exam, $course] = $this->find($teacher, $examId, $courseId);
        $state = $this->state($exam);
        if ($state['reason'] === 'school') {
            throw $this->closed('school');
        }

        $ca = ExamMarks::caOf($exam);
        $caMarks = $ca ? $this->marksOf($ca, $courseId) : collect();
        $marks = $this->marksOf($exam, $courseId);
        $number = fn ($value) => $value === null ? null : round((float) $value, 2);

        return [
            'exam_id' => $exam->id,
            'exam_name' => $exam->examType?->exam_name ?? 'Exam',
            'exam_kind' => $exam->examType?->type,
            'class' => TeacherLessons::classOf($exam->schoolYear?->specialty),
            'course' => $course->only(['id', 'course_code', 'course_title']),
            'entry' => $state,
            'max_mark' => ExamMarks::maximum($exam, $ca),
            'ca_max' => $ca ? (float) $ca->max_score : null,
            'total_max' => (float) $exam->max_score,
            'grades' => $this->marks->scale($exam)->map(fn ($grade) => [
                'letter_grade' => $grade->grade?->letter_grade,
                ...$grade->only(['grade_points', 'minimum_score', 'maximum_score', 'result', 'resit_result', 'performance']),
            ])->values()->all(),
            'candidates' => ExamCandidate::where('exam_id', $exam->id)
                ->with('student:id,name,first_name,last_name,matricule')
                ->get()
                ->filter(fn ($candidate) => $candidate->student)
                ->map(function ($candidate) use ($caMarks, $marks, $number) {
                    $student = $candidate->student;
                    $total = $marks->get($student->id);
                    $caMark = $caMarks->get($student->id);

                    return [
                        'candidate_id' => $candidate->id,
                        'name' => trim((string) ($student->name ?: "{$student->first_name} {$student->last_name}")) ?: 'Student',
                        'matricule' => $student->matricule,
                        'ca_mark' => $number($caMark),
                        'mark' => $total === null ? null : $number($total - (float) $caMark),
                    ];
                })
                ->sortBy(fn ($row) => mb_strtolower($row['name']))
                ->values()
                ->all(),
        ];
    }

    /**
     * Saves marks, all or none, and returns the sheet as it now is.
     *
     * @param array<int, array{candidate_id: string, mark: float|int|null}> $rows a null mark removes it
     */
    public function save(Teacher $teacher, string $examId, string $courseId, array $rows): array
    {
        [$exam] = $this->find($teacher, $examId, $courseId);
        $state = $this->state($exam);
        if (! $state['can_enter']) {
            throw $this->closed($state['reason']);
        }
        $ca = ExamMarks::caOf($exam);
        $maximum = ExamMarks::maximum($exam, $ca);
        $rows = collect($rows)->pluck('mark', 'candidate_id');

        DB::transaction(function () use ($exam, $courseId, $rows, $ca, $maximum) {
            // Always in the same order, so two people saving at once can't block each other.
            $candidates = ExamCandidate::where('exam_id', $exam->id)->whereIn('id', $rows->keys())
                ->with('student')->orderBy('id')->lockForUpdate()->get();
            if ($candidates->count() !== $rows->count()) {
                throw new AppException('CANDIDATE_NOT_FOUND', 404, 'Student Not Found', 'Some of these students no longer write this exam. Refresh the list and try again.');
            }
            $caMarks = $ca ? $this->marksOf($ca, $courseId) : collect();

            foreach ($candidates as $candidate) {
                $mark = $rows[$candidate->id];
                if ($mark === null) {
                    $this->marks->remove($exam, $candidate, $courseId);
                    continue;
                }
                $name = $candidate->student?->name ?: 'A student';
                if ((float) $mark > $maximum) {
                    throw new AppException('MARK_TOO_HIGH', 422, 'Mark Too High', "{$name}: the mark can't be more than {$maximum}.");
                }
                $caMark = $caMarks->get($candidate->student_id);
                if ($ca && $caMark === null) {
                    throw new AppException('CA_MARK_MISSING', 422, 'CA Mark Missing', "{$name} has no CA mark in this course yet. Enter it first: the exam mark is added to it.");
                }
                $this->marks->put($exam, $candidate, $courseId, (float) $mark, $ca ? (float) $caMark : null);
            }
        });
        // After saving, so the last two teachers to finish see each other's marks.
        $this->marks->syncResitExam($exam);

        Log::info('Marks saved by a teacher.', ['teacher_id' => $teacher->id, 'exam_id' => $exam->id, 'course_id' => $courseId, 'candidates' => $rows->keys()->all()]);

        return $this->sheet($teacher, $examId, $courseId);
    }

    /** @return array{0: Exam, 1: Courses} the exam and the course of it the teacher teaches that class */
    private function find(Teacher $teacher, string $examId, string $courseId): array
    {
        $exam = Exam::with(['examType', 'schoolYear.specialty.level'])->find($examId);
        $here = $exam ? $this->semesters->branches($teacher)->firstWhere('school_branch_id', $exam->school_branch_id) : null;
        $course = $here
            ? self::taughtIn($exam, $this->lessons->courses($here, $this->lessons->forTeacher($here)))->firstWhere('id', $courseId)
            : null;

        return $course ? [$exam, $course] : throw new AppException('EXAM_COURSE_NOT_FOUND', 404, 'Course Not Found', 'You do not teach this course to the class that writes this exam.');
    }

    /** Which of the teacher's courses the exam's class writes in it. */
    public static function taughtIn($exam, Collection $courses): Collection
    {
        // An end of year resit has the courses of every semester.
        $anySemester = (bool) $exam->examType?->isEndOfYearResit();

        return $courses->filter(fn ($course) => ($anySemester || $course->semester_id === $exam->examType?->semester_id)
            && $course->specialties->contains('id', $exam->schoolYear?->specialty_id))->values();
    }

    /** [student id => stored score] of one course. */
    private function marksOf(Exam $exam, string $courseId): Collection
    {
        return ExamScore::where('exam_scores.exam_id', $exam->id)
            ->where('exam_scores.course_id', $courseId)
            ->join('exam_candidates', 'exam_candidates.id', '=', 'exam_scores.candidate_id')
            ->toBase()
            ->pluck('exam_scores.score', 'exam_candidates.student_id');
    }

    private function closed(string $reason): AppException
    {
        [$code, $title, $description] = match ($reason) {
            'school' => [403, 'Your School Enters These Marks', 'Teachers do not enter the marks of this level. Contact your school administration.'],
            'published' => [409, 'Results Already Published', 'Students can see these results, so only your school administration can change them.'],
            'not_started' => [409, 'Exam Not Started', 'You can enter marks once this exam has started.'],
            'no_grades' => [409, 'No Grade Scale', 'Your school has not set the grade scale of this exam yet.'],
            'no_ca' => [409, 'No CA', 'Your school has not created the CA that counts in this exam yet.'],
        };

        return new AppException('MARKS_CLOSED', $code, $title, $description);
    }
}
