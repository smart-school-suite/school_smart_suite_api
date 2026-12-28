<?php

namespace App\Services\Semester;

use App\Constant\Enums\SystemState;
use App\Models\Courses;
use App\Models\SchoolSemester;
use App\Models\Teacher;
use App\Services\Teacher\TeacherLessons;
use App\Support\Teacher\BranchTag;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * The semesters a teacher teaches in, for the teacher app's Semester tab.
 *
 * A school semester belongs to one class (a specialty's school year), and a
 * teacher has several classes, so the same semester of the same school year
 * is one item here with each class inside it. The classes are those of the
 * teacher's lessons, of the courses assigned to them, and of the specialties
 * the school put them in.
 */
class TeacherSemesters
{
    public function __construct(private TeacherLessons $lessons) {}

    /**
     * Newest school year first, then by semester order. Each item:
     * [
     *   'id', 'semester_id', 'semester_name', 'semester_count', 'school_year',
     *   'start_date', 'end_date' (first class to start, last to end),
     *   'status' => 'upcoming' | 'ongoing' | 'finished' | null,
     *   'is_current' => the semester the app opens on,
     *   'timetable_published' => for at least one class,
     *   'courses_count', 'total_credits' (the teacher's own courses),
     *   'weekly_lessons',
     *   'classes' => [['school_semester_id', 'specialty_id', 'specialty_name', 'level_name', 'level_number',
     *                  'start_date', 'end_date', 'status', 'timetable_published', 'courses_count']],
     *   'school_branch',
     * ]
     */
    public function forTeacher(Teacher $teacher): array
    {
        $lessons = $this->lessons->forTeacher($teacher);

        return $this->build($teacher, $lessons, $this->lessons->courses($teacher, $lessons));
    }

    public function build(Teacher $teacher, Collection $lessons, Collection $courses): array
    {
        $branch = BranchTag::for($teacher->school_branch_id);

        $items = $this->semesters($teacher, $lessons, $courses)
            ->groupBy(fn (SchoolSemester $s) => ($s->schoolYear?->system_academic_year_id ?? $s->school_year_id) . '|' . $s->semester_id)
            ->map(fn (Collection $group, string $key) => $this->item($key, $group, $lessons, $courses, $branch))
            ->sortBy([
                fn ($a, $b) => strcmp($b['school_year'] ?? '', $a['school_year'] ?? ''),
                fn ($a, $b) => ($a['semester_count'] ?? PHP_INT_MAX) <=> ($b['semester_count'] ?? PHP_INT_MAX),
                fn ($a, $b) => strcmp($a['start_date'] ?? '', $b['start_date'] ?? ''),
            ])
            ->values();

        // The one running today, else the next to start, else the last to end.
        $with = fn (SystemState $status) => $items->filter(fn ($s) => $s['status'] === $status->value);
        $pick = $with(SystemState::ONGOING)->sortByDesc('weekly_lessons')->keys()->first()
            ?? $with(SystemState::UPCOMING)->sortBy('start_date')->keys()->first()
            ?? $with(SystemState::FINISHED)->sortByDesc('end_date')->keys()->first();

        return $items->map(fn ($item, $key) => [...$item, 'is_current' => $key === $pick])->all();
    }

    private function semesters(Teacher $teacher, Collection $lessons, Collection $courses): Collection
    {
        $taught = $lessons->flatMap(fn (array $l) => array_column($l['classes'], 'school_semester_id'))->unique()->values();
        $ownSpecialties = $teacher->specialties()->pluck('specialties.id');

        return SchoolSemester::where('school_branch_id', $teacher->school_branch_id)
            ->where(function ($query) use ($taught, $ownSpecialties, $courses) {
                $query->whereIn('id', $taught)
                    ->orWhereHas('schoolYear', fn ($year) => $year->whereIn('specialty_id', $ownSpecialties));
                foreach ($courses as $course) {
                    $query->orWhere(fn ($q) => $q
                        ->where('semester_id', $course->semester_id)
                        ->whereHas('schoolYear', fn ($year) => $year->whereIn('specialty_id', $course->specialties->pluck('id'))));
                }
            })
            ->with(['schoolYear.specialty.level', 'schoolYear.systemAcademicYear', 'semester'])
            ->get();
    }

    private function item(string $key, Collection $group, Collection $lessons, Collection $courses, ?array $branch): array
    {
        $first = $group->first();
        $semesterCourses = $courses->where('semester_id', $first->semester_id);

        $classes = $group->map(function (SchoolSemester $s) use ($semesterCourses) {
            $specialty = $s->schoolYear?->specialty;

            return [
                'school_semester_id' => $s->id,
                ...TeacherLessons::classOf($specialty),
                'start_date' => self::day($s->start_date)?->toDateString(),
                'end_date' => self::day($s->end_date)?->toDateString(),
                'status' => self::status($s->start_date, $s->end_date),
                'timetable_published' => (bool) $s->timetable_published,
                'courses_count' => $semesterCourses->filter(fn (Courses $c) => $c->specialties->contains('id', $specialty?->id))->count(),
            ];
        })
            // The classes the teacher has courses with first.
            ->sortBy([['courses_count', 'desc'], ['specialty_name', 'asc'], ['level_number', 'asc']])
            ->values();

        $statuses = $classes->pluck('status');
        $status = collect([SystemState::ONGOING->value, SystemState::UPCOMING->value, SystemState::FINISHED->value])
            ->first(fn (string $s) => $statuses->contains($s));
        $ids = $classes->pluck('school_semester_id')->all();
        $specialtyIds = $classes->pluck('specialty_id');
        // Only courses one of these classes takes.
        $taught = $semesterCourses->filter(fn (Courses $c) => $c->specialties->pluck('id')->intersect($specialtyIds)->isNotEmpty());

        return [
            'id' => $key,
            'semester_id' => $first->semester_id,
            'semester_name' => $first->semester?->name,
            'semester_count' => $first->semester?->count,
            'school_year' => $first->schoolYear?->systemAcademicYear?->name,
            'start_date' => $classes->pluck('start_date')->filter()->min(),
            'end_date' => $classes->pluck('end_date')->filter()->max(),
            'status' => $status,
            'is_current' => false,
            'timetable_published' => $classes->contains('timetable_published', true),
            'courses_count' => $taught->count(),
            'total_credits' => (int) $taught->sum('credit'),
            'weekly_lessons' => $lessons->filter(fn (array $l) => array_intersect(array_column($l['classes'], 'school_semester_id'), $ids))->count(),
            'classes' => $classes->all(),
            'school_branch' => $branch,
        ];
    }

    private static function status($start, $end): ?string
    {
        $today = now()->startOfDay();
        $start = self::day($start);
        $end = self::day($end);

        return match (true) {
            $start && $today->lt($start) => SystemState::UPCOMING->value,
            $end && $today->gt($end) => SystemState::FINISHED->value,
            $start && $end => SystemState::ONGOING->value,
            default => null,
        };
    }

    // SchoolSemester's casts are misnamed ($cast), so the dates are strings.
    private static function day($value): ?Carbon
    {
        return $value ? Carbon::parse($value)->startOfDay() : null;
    }
}
