<?php

namespace App\Services\SemesterTimetable;

use App\Constant\Enums\SystemState;
use App\Models\Teacher;
use App\Services\Exam\TeacherExams;
use App\Services\Semester\TeacherSemesters;
use App\Services\Teacher\TeacherLessons;
use App\Support\Teacher\BranchTag;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * The weekly timetable a teacher follows, as the teacher app shows it, in the
 * shape of the student one (StudentTimetable).
 *
 * A teacher's classes each have their own semester dates and timetable. The
 * calendar covers every semester running today, else the next to start, else
 * the last to end, and each lesson's classes say when they have it.
 */
class TeacherTimetable
{
    public function __construct(
        private TeacherLessons $lessons,
        private TeacherSemesters $semesters,
        private TeacherExams $exams,
    ) {}

    /**
     * [
     *   'status' => 'current' | 'upcoming' | 'past' | null,
     *   'school_semester' => ['id', 'semester' => ['name'], 'school_year', 'start_date', 'end_date'] or null,
     *   'timetable' => ['timetable' => [['day', 'slots']]], or null until a class's timetable is published;
     *       each slot has its classes, with the dates they have it between
     *       ('starts_on', 'ends_on'), and its school branch,
     *   'papers' => the teacher's exam papers still to come (see TeacherExams::duties),
     *   'exam_periods' => the days each class is in exams, without lessons,
     *   'school_branch',
     * ]
     */
    public function current(Teacher $teacher): array
    {
        $lessons = $this->lessons->forTeacher($teacher);
        $semesters = collect($this->semesters->build($teacher, $lessons, $this->lessons->courses($teacher, $lessons)));
        $running = $semesters->where('status', SystemState::ONGOING->value);
        $shown = ($running->isNotEmpty() ? $running : $semesters->where('is_current', true))->values();
        $duties = $this->exams->duties($teacher);
        $branch = BranchTag::for($teacher->school_branch_id);

        return [
            'status' => match ($shown->first()['status'] ?? null) {
                SystemState::ONGOING->value => 'current',
                SystemState::UPCOMING->value => 'upcoming',
                SystemState::FINISHED->value => 'past',
                default => null,
            },
            'school_semester' => $this->span($shown, collect($duties['papers'])),
            'timetable' => $shown->contains('timetable_published', true)
                ? ['timetable' => $this->days($lessons, $shown, $branch)]
                : null,
            ...$duties,
            'school_branch' => $branch,
        ];
    }

    /**
     * Everything the teacher app's Schedule can show, so that it can switch
     * between schools, classes and semesters by itself: every school branch
     * the teacher can use now, the one they are in first, and every semester,
     * finished ones too.
     *
     * [
     *   'classes' => one row per class and semester: ['id' => school semester id, 'semester_key',
     *       'semester_name', 'semester_count', 'school_year', 'specialty_id', 'specialty_name', 'level_name',
     *       'level_number', 'start_date', 'end_date', 'status', 'timetable_published',
     *       'courses_count' => how many courses the teacher gives the class, 'school_branch'],
     *   'timetable' => [['day', 'slots']], slots as current() gives them,
     *   'papers', 'exam_periods' => see TeacherExams::duties,
     *   'closed_schools' => see TeacherSemesters::closedBranches: nothing of theirs is in the rest,
     * ]
     */
    public function schedule(Teacher $teacher): array
    {
        $branches = $this->semesters->branches($teacher)->map(function (Teacher $inBranch) {
            $lessons = $this->lessons->forTeacher($inBranch);
            $semesters = collect($this->semesters->build($inBranch, $lessons, $this->lessons->courses($inBranch, $lessons)));

            return [
                'classes' => $semesters->flatMap(fn (array $semester) => array_map(fn (array $class) => [
                    'id' => $class['school_semester_id'],
                    'semester_key' => $semester['id'],
                    ...Arr::only($semester, ['semester_name', 'semester_count', 'school_year']),
                    ...Arr::except($class, ['school_semester_id', 'courses']),
                    'school_branch' => $semester['school_branch'],
                ], $semester['classes'])),
                'days' => $this->days($lessons, $semesters, BranchTag::for($inBranch->school_branch_id)),
                ...$this->exams->duties($inBranch),
            ];
        });
        $all = fn (string $key) => $branches->flatMap(fn (array $branch) => $branch[$key])->values();

        return [
            'classes' => $all('classes')->all(),
            'timetable' => $all('days')
                ->groupBy('day')
                ->map(fn (Collection $days, string $day) => [
                    'day' => $day,
                    'slots' => $days->flatMap(fn (array $d) => $d['slots'])->sortBy('start_time')->values()->all(),
                ])
                ->values()
                ->all(),
            'papers' => $all('papers')->sortBy(fn (array $p) => $p['date'] . ' ' . $p['start_time'])->values()->all(),
            'exam_periods' => $all('exam_periods')->all(),
            'closed_schools' => $this->semesters->closedBranches($teacher),
        ];
    }

    /** The shown semesters as one, long enough to reach the last exam paper. */
    private function span(Collection $shown, Collection $papers): ?array
    {
        if ($shown->isEmpty() && $papers->isEmpty()) {
            return null;
        }

        $names = $shown->pluck('semester_name')->filter()->unique();
        $dates = $papers->pluck('date');

        return [
            'id' => $shown->pluck('id')->implode(',') ?: 'exams',
            'semester' => ['name' => $names->implode(' & ') ?: null],
            'school_year' => $shown->pluck('school_year')->filter()->first(),
            // Only without a semester do the papers say when it starts.
            'start_date' => $shown->pluck('start_date')->filter()->min() ?? $dates->min(),
            'end_date' => $shown->pluck('end_date')->filter()->merge($dates)->max(),
        ];
    }

    private function days(Collection $lessons, Collection $shown, ?array $branch): array
    {
        $dates = $shown->flatMap(fn (array $semester) => $semester['classes'])->keyBy('school_semester_id');

        return $lessons
            ->map(function (array $lesson) use ($dates, $branch) {
                $classes = collect($lesson['classes'])
                    ->filter(fn (array $class) => $dates->has($class['school_semester_id']))
                    ->map(fn (array $class) => [
                        ...$class,
                        'starts_on' => $dates[$class['school_semester_id']]['start_date'],
                        'ends_on' => $dates[$class['school_semester_id']]['end_date'],
                    ])
                    ->values()
                    ->all();

                return [...$lesson, 'classes' => $classes, 'school_branch' => $branch];
            })
            ->filter(fn (array $lesson) => $lesson['classes'])
            ->groupBy('day')
            ->map(fn (Collection $slots, string $day) => ['day' => $day, 'slots' => $slots->values()->all()])
            ->values()
            ->all();
    }
}
