<?php

namespace App\Services\Exam;

use App\Exceptions\AppException;
use App\Models\Exam\Exam;
use App\Models\ExamTimetable\ExamSessionInvigilator;
use App\Models\ExamTimetable\ExamTimetableSlot;
use App\Models\ResitExam;
use App\Models\Resitexamtimetable;
use App\Models\ResitTimetable\ResitSessionInvigilator;
use App\Models\Teacher;
use App\Services\ExamEvaluation\ExamMarks;
use App\Services\ExamEvaluation\TeacherMarks;
use App\Services\Semester\TeacherSemesters;
use App\Services\Teacher\TeacherLessons;
use App\Support\Teacher\BranchTag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The exams and resits that concern a teacher, and their timetables.
 *
 * An exam belongs to one class (a specialty's school year) and one semester.
 * It concerns a teacher when that class writes one of their courses in that
 * semester, or when they invigilate one of its papers. Exams that ended more
 * than a year ago are left out.
 */
class TeacherExams
{
    private const RELATIONS = ['examType.semesters', 'schoolYear.specialty.level', 'schoolYear.systemAcademicYear'];

    public function __construct(private TeacherLessons $lessons, private TeacherSemesters $semesters, private TeacherMarks $marks, private ExamMarks $examMarks) {}

    /**
     * The exams the teacher's own courses are written in, at every school
     * branch they can use now, grouped by semester. Those they only
     * invigilate are on the Schedule (duties()).
     */
    public function bySemester(Teacher $teacher): array
    {
        $rows = $this->semesters->branches($teacher)->flatMap(function (Teacher $here) {
            $courses = $this->courses($here);
            $branch = BranchTag::for($here->school_branch_id);
            $exams = $this->exams($here, $courses)->filter(fn (Model $exam) => TeacherMarks::taughtIn($exam, $courses)->isNotEmpty());
            $progress = TeacherMarks::progress($exams->pluck('id'));

            return $exams->map(fn (Model $exam) => [
                'exam' => $exam,
                'item' => $this->item($exam, $here, $courses, $branch, $progress),
            ]);
        });

        return $rows
            ->sortBy(fn (array $row) => $row['exam']->start_date?->toDateString() ?? '9999-12-31')
            ->groupBy(fn (array $row) => (string) $row['exam']->examType?->semester_id)
            ->sortBy(fn (Collection $same) => $same->first()['exam']->examType?->semesters?->count ?? PHP_INT_MAX)
            ->map(fn (Collection $same) => [
                'semester' => $same->first()['exam']->examType?->semesters?->name,
                'semesterId' => $same->first()['exam']->examType?->semester_id,
                'exams' => $same->pluck('item')->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * When the teacher's own courses are written in one exam (or resit).
     * Without a course of theirs in it, the papers they invigilate.
     */
    public function timetable(Teacher $teacher, string $examId, bool $resit): array
    {
        $courses = $this->courses($teacher);
        $exam = $this->exams($teacher, $courses, $examId)
            ->first(fn (Model $e) => $e->id === $examId && ($e instanceof ResitExam) === $resit);

        if (! $exam) {
            throw new AppException('Exam Not Found', 404, 'Exam Not Found', "We couldn't find this exam among your exams.");
        }

        $branch = BranchTag::for($teacher->school_branch_id);
        $papers = $this->slots($exam)->map(fn (Model $slot) => $this->paper($slot, $exam, $teacher, $courses, $branch));
        $show = TeacherMarks::taughtIn($exam, $courses)->isNotEmpty() ? 'is_my_course' : 'is_invigilating';

        return [
            'exam' => $this->summary($exam, $branch),
            'slots' => $papers->where($show, true)->values()->all(),
        ];
    }

    /**
     * The grade scale of one of the teacher's exams or resits, at any of
     * their branches: { exam_id, max_score, ca_max (null unless a CA counts
     * in it), grades (none until the school sets them) }.
     */
    public function grades(Teacher $teacher, string $examId): array
    {
        $exam = $this->semesters->branches($teacher)
            ->map(fn (Teacher $here) => $this->exams($here, $this->courses($here), $examId)->first())
            ->first(fn (?Model $exam) => $exam !== null);

        if (! $exam) {
            throw new AppException('Exam Not Found', 404, 'Exam Not Found', "We couldn't find this exam among your exams.");
        }
        $ca = $exam instanceof Exam ? ExamMarks::caOf($exam) : null;

        return [
            'exam_id' => $exam->id,
            'max_score' => $exam->max_score,
            'ca_max' => $ca?->max_score,
            'grades' => $this->examMarks->grades($exam),
        ];
    }

    /**
     * For Home and the Schedule: the teacher's own papers (of their courses,
     * or that they invigilate) in exams that are not over, and the days each
     * class spends in exams. A class has no lessons on those days.
     *
     * @return array{papers: array, exam_periods: array}
     */
    public function duties(Teacher $teacher): array
    {
        $courses = $this->courses($teacher);
        $branch = BranchTag::for($teacher->school_branch_id);
        $papers = collect();
        $periods = collect();

        foreach ($this->exams($teacher, $courses) as $exam) {
            $slots = $this->slots($exam)->filter(fn (Model $slot) => $slot->date);
            if ($slots->isEmpty() || $slots->last()->date->toDateString() < now()->toDateString()) {
                continue;
            }
            if (! $exam instanceof ResitExam) {
                $periods->push([
                    'specialty_id' => $exam->schoolYear?->specialty_id,
                    'exam_name' => $exam->examType?->exam_name,
                    'first_day' => $slots->first()->date->toDateString(),
                    'last_day' => $slots->last()->date->toDateString(),
                ]);
            }
            $papers->push(...$slots
                ->map(fn (Model $slot) => $this->paper($slot, $exam, $teacher, $courses, $branch))
                ->filter(fn (array $paper) => $paper['is_my_course'] || $paper['is_invigilating']));
        }

        return [
            // Classes that write a joint course together share the paper.
            'papers' => $papers
                ->groupBy(fn (array $p) => implode('|', [$p['course_id'], $p['date'], $p['start_time'], $p['end_time']]))
                ->map(fn (Collection $same) => [
                    ...$same->first(),
                    'is_invigilating' => $same->contains('is_invigilating', true),
                    'halls' => $same->pluck('halls')->flatten()->unique()->values()->all(),
                    'classes' => $same->pluck('classes')->flatten(1)->unique()->values()->all(),
                ])
                ->sortBy(fn (array $p) => $p['date'] . ' ' . $p['start_time'])->values()->all(),
            'exam_periods' => $periods->values()->all(),
        ];
    }

    private function courses(Teacher $teacher): Collection
    {
        return $this->lessons->courses($teacher, $this->lessons->forTeacher($teacher));
    }

    /** The teacher's exams and resits; with an id, only the one it names. */
    private function exams(Teacher $teacher, Collection $courses, ?string $id = null): Collection
    {
        $invigilates = fn ($query) => $query
            ->where('actorable_type', $teacher->getMorphClass())
            ->where('actorable_id', $teacher->id);

        $query = fn (Builder $query, string $slots, string $invigilators, string $examKey, string $slotKey) => $query
            ->where('school_branch_id', $teacher->school_branch_id)
            ->when($id, fn ($q) => $q->where('id', $id))
            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', now()->subYear()->toDateString()))
            ->where(function ($mine) use ($courses, $invigilates, $slots, $invigilators, $examKey, $slotKey) {
                $mine->whereIn('id', $slots::whereIn('id', $invigilators::whereHas('invigilator', $invigilates)->select($slotKey))->select($examKey));
                foreach ($courses as $course) {
                    $mine->orWhere(fn ($q) => $q
                        ->whereHas('examType', fn ($type) => $type->where('semester_id', $course->semester_id)->orWhere('semester', 'end_of_year'))
                        ->whereHas('schoolYear', fn ($year) => $year->whereIn('specialty_id', $course->specialties->pluck('id'))));
                }
            })
            ->with(self::RELATIONS)
            ->get();

        return collect($query(Exam::query(), ExamTimetableSlot::class, ExamSessionInvigilator::class, 'exam_id', 'exam_slot_id'))
            ->concat($query(ResitExam::query(), Resitexamtimetable::class, ResitSessionInvigilator::class, 'resit_exam_id', 'resit_slot_id'));
    }

    /** The exam's papers in date and time order. */
    private function slots(Exam|ResitExam $exam): Collection
    {
        $slots = $exam instanceof ResitExam
            ? Resitexamtimetable::where('resit_exam_id', $exam->id)
                ->with(['course', 'sessionHalls.hall', 'sessionHalls.invigilators.invigilator.invigilatable'])
            : ExamTimetableSlot::where('exam_id', $exam->id)
                ->with(['course', 'examSessionHall.hall', 'examSessionHall.invigilators.invigilator.invigilatable']);

        return $slots->where('school_branch_id', $exam->school_branch_id)
            ->get()
            ->sortBy(fn (Model $s) => $s->date?->toDateString() . ' ' . $this->clock($s, 'start_time'))
            ->values();
    }

    private function paper(Model $slot, Exam|ResitExam $exam, Teacher $teacher, Collection $courses, ?array $branch): array
    {
        $sessions = $exam instanceof ResitExam ? $slot->sessionHalls : $slot->examSessionHall;
        $people = fn (Collection $sessions) => $sessions
            ->flatMap(fn ($session) => $session->invigilators)
            ->map(fn ($s) => $s->invigilator?->invigilatable)
            ->filter();
        // The halls where the teacher invigilates; else every hall of the paper.
        $mine = $sessions->filter(fn ($session) => $people(collect([$session]))->contains(fn ($person) => $person->is($teacher)));
        $halls = $mine->isNotEmpty() ? $mine : $sessions;

        return [
            'id' => $slot->id,
            'exam_id' => $exam->id,
            'exam_name' => $exam->examType?->exam_name ?? 'Exam',
            'exam_kind' => $exam instanceof ResitExam ? 'resit' : $exam->examType?->type,
            'course_id' => $slot->course_id,
            'course_title' => $slot->course?->course_title,
            'course_code' => $slot->course?->course_code,
            'course_credit' => (int) ($slot->course?->credit ?? 0),
            'date' => $slot->date?->toDateString(),
            'start_time' => $this->clock($slot, 'start_time'),
            'end_time' => $this->clock($slot, 'end_time'),
            'halls' => $halls->map(fn ($session) => $session->hall?->name)->filter()->unique()->values()->all(),
            'invigilators' => $people($sessions)
                ->unique(fn ($person) => $person::class . $person->getKey())
                ->map(fn ($person) => [
                    'id' => $person->getKey(),
                    'name' => $person->name ?? trim(($person->first_name ?? '') . ' ' . ($person->last_name ?? '')),
                ])
                ->values()
                ->all(),
            'is_my_course' => $courses->contains('id', $slot->course_id),
            'is_invigilating' => $mine->isNotEmpty(),
            'classes' => [TeacherLessons::classOf($exam->schoolYear?->specialty)],
            'semester_key' => TeacherLessons::semesterKey($exam->schoolYear, $exam->examType?->semester_id),
            'semester_name' => $exam->examType?->semesters?->name,
            'school_branch' => $branch,
        ];
    }

    private function item(Exam|ResitExam $exam, Teacher $teacher, Collection $courses, ?array $branch, array $progress): array
    {
        $papers = $this->slots($exam)->map(fn (Model $slot) => $this->paper($slot, $exam, $teacher, $courses, $branch));
        $mine = $papers->where('is_my_course', true);

        return [
            ...array_diff_key($this->summary($exam, $branch), ['semester' => 1, 'semester_id' => 1]),
            'level_id' => $exam->schoolYear?->specialty?->level_id,
            'specialty_id' => $exam->schoolYear?->specialty_id,
            'description' => $exam->examType?->description,
            // Papers of the teacher's own courses are on the timetable.
            'timetable_created' => $mine->isNotEmpty(),
            // Whether they can enter marks now (TeacherMarks::state()); null for a resit.
            'mark_entry' => $exam instanceof ResitExam ? null : $this->marks->state($exam),
            'candidates_count' => (int) ($progress['candidates'][$exam->id] ?? 0),
            'courses' => TeacherMarks::taughtIn($exam, $courses)
                ->map(fn ($c) => [
                    ...$c->only(['id', 'course_code', 'course_title']),
                    'marked_count' => $progress['marked']["{$exam->id}|{$c->id}"] ?? 0,
                    'paper' => ($paper = $mine->firstWhere('course_id', $c->id)) ? array_intersect_key($paper, ['date' => 1, 'start_time' => 1, 'end_time' => 1, 'halls' => 1]) : null,
                ])
                ->all(),
            'invigilation_count' => $papers->where('is_invigilating', true)->count(),
        ];
    }

    private function summary(Exam|ResitExam $exam, ?array $branch): array
    {
        $type = $exam->examType;
        $specialty = $exam->schoolYear?->specialty;

        return [
            'exam_id' => $exam->id,
            'exam_name' => $type?->exam_name ?? 'Exam',
            'exam_kind' => $exam instanceof ResitExam ? 'resit' : $type?->type,
            'semester' => $type?->semesterLabel(),
            'semester_id' => $type?->semester_id,
            'specialty_name' => $specialty?->specialty_name,
            'level_name' => $specialty?->level?->name,
            'academic_year' => $exam->schoolYear?->systemAcademicYear?->name,
            'start_date' => $exam->start_date?->toDateString(),
            'end_date' => $exam->end_date?->toDateString(),
            'school_branch' => $branch,
        ];
    }

    /** "HH:MM" from the column as stored ("08:00", "08:00:00" or a full datetime). */
    private function clock(Model $slot, string $column): string
    {
        return preg_match('/(\d{1,2}):(\d{2})/', (string) $slot->getRawOriginal($column), $m) ? sprintf('%02d:%s', $m[1], $m[2]) : '00:00';
    }
}
