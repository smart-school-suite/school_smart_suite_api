<?php

namespace App\Services\SemesterTimetable;

use App\Exceptions\AppException;
use App\Models\Course\CourseSpecialty;
use App\Models\Hall;
use App\Models\PeriodDuration\PeriodDuration;
use App\Models\SchoolSemester;
use App\Models\SpecialtyHall;
use App\Models\Teacher\TeacherSpecialty;
use App\Models\TeacherCoursePreference;
use App\Schedular\SemesterTimetable\Grid\DayPeriodGenerator;
use App\Schedular\SemesterTimetable\Solution\Support\Text;
use App\Schedular\SemesterTimetable\Solution\Support\Time;
use App\Services\SemesterTimetable\Support\ActiveCommitments;
use Illuminate\Support\Collection;

/**
 * Ready-made lessons for one day of a semester timetable: for each period of
 * the day, every course of the class with a teacher of that course and a hall
 * the class can use, all free at that time. Any option can be requested as a
 * requested assignment and generation can place it as it is.
 *
 * The same data generation uses decides what is offered: the specialty's
 * active courses for the semester (joint courses are timed on their own
 * page), their active teachers who teach the specialty, and the specialty's
 * available halls with a hall type. A teacher or hall is busy when it has a
 * lesson in another semester's active timetable or a joint course slot this
 * class does not share; a period of a joint course the class shares is taken.
 */
class AssignmentOptionService
{
    private const DEFAULT_START = '08:00';
    private const DEFAULT_END = '17:00';

    public function __construct(private ActiveCommitments $commitments) {}

    public function options(object $currentSchool, array $params): array
    {
        $branchId = $currentSchool->id;
        $day = strtolower($params['day']);
        $duration = $this->duration($params['period_duration_id']);
        $semester = $this->semester($branchId, $params['school_semester_id']);
        $specialtyId = $semester->schoolYear?->specialty_id;

        $teaching = $this->teaching($branchId, $semester, $specialtyId);
        $halls = $this->halls($branchId, $specialtyId);
        $teacherIds = $teaching->pluck('teacher.id')->unique()->values()->all();
        $hallIds = $halls->pluck('id')->all();

        $busy = $this->commitments->timetableLessons($branchId, exceptSemesterId: $semester->id, day: $day, teacherIds: $teacherIds, hallIds: $hallIds)
            ->concat(
                $this->commitments->jointCourseSlots($branchId, sharedWithSemesterId: $semester->id, day: $day, teacherIds: $teacherIds, hallIds: $hallIds)
                    ->reject(fn(array $slot) => $slot['shared_with_semester'])
            )
            ->concat($this->commitments->teacherLessonsElsewhere($branchId, $teacherIds, [$semester->id], $day));
        $classBusy = $this->commitments->jointCourseSlots($branchId, sharedWithSemesterId: $semester->id, day: $day, onlySharedWithSemester: true);

        // Lighter teachers and halls first, so the first option of a course spreads the load.
        $load = fn(string $field, string $id) => $busy->where($field, $id)->sum(fn(array $slot) => $slot['end'] - $slot['start']);
        $teaching = $teaching->sortBy([
            fn($a, $b) => strcasecmp($a->course->course_title, $b->course->course_title),
            fn($a, $b) => $load('teacher_id', $a->teacher->id) <=> $load('teacher_id', $b->teacher->id),
        ])->values();
        $halls = $halls->sortBy([
            fn($a, $b) => $load('hall_id', $a->id) <=> $load('hall_id', $b->id),
            fn($a, $b) => strcasecmp($a->name, $b->name),
        ])->values();

        [$windowStart, $windowEnd] = $this->window($params, (int) $duration->minutes);
        $breaks = collect($params['breaks'] ?? [])
            ->map(fn(array $break) => ['start' => Time::toMinutes($break['start_time']), 'end' => Time::toMinutes($break['end_time'])])
            ->all();
        $periods = app(DayPeriodGenerator::class)->generate($windowStart, $windowEnd, (int) $duration->minutes, $breaks)['periods'];

        $result = [];
        foreach ($periods as ['start' => $start, 'end' => $end]) {
            $result[] = $this->period($start, $end, $teaching, $halls, $busy, $classBusy);
        }

        $optionCount = array_sum(array_map(fn(array $period) => count($period['options']), $result));
        $openPeriods = count(array_filter($result, fn(array $period) => !empty($period['options'])));

        return [
            'day' => $day,
            'day_label' => Text::day($day),
            'duration' => ['id' => $duration->id, 'name' => $duration->name, 'minutes' => (int) $duration->minutes],
            'courses' => $teaching->pluck('course')->unique('id')->map(fn($course) => $this->courseData($course))->values()->all(),
            'periods' => $result,
            'summary' => [
                'option_count' => $optionCount,
                'period_count' => count($result),
                'open_period_count' => $openPeriods,
                'message' => $this->message($day, $optionCount, $openPeriods, $teaching, $halls),
            ],
        ];
    }

    private function period(int $start, int $end, Collection $teaching, Collection $halls, Collection $busy, Collection $classBusy): array
    {
        $period = [
            'start_time' => Time::toTime($start),
            'end_time' => Time::toTime($end),
            'time' => Text::time(Time::toTime($start), Time::toTime($end)),
            'options' => [],
            'reasons' => [],
        ];

        $classClash = $classBusy->first(fn(array $slot) => Time::overlaps($start, $end, $slot['start'], $slot['end']));
        if ($classClash) {
            $period['reasons'][] = 'This class has ' . ($classClash['course_name'] ?? 'a joint course') . ' at ' . Text::time($classClash['start_time'], $classClash['end_time']) . ' (joint course)';

            return $period;
        }

        $clash = fn(string $field, string $id) => $busy->contains(
            fn(array $slot) => $slot[$field] === $id && Time::overlaps($start, $end, $slot['start'], $slot['end'])
        );
        $freeTeaching = $teaching->reject(fn($row) => $clash('teacher_id', $row->teacher->id));
        $freeHalls = $halls->reject(fn(Hall $hall) => $clash('hall_id', $hall->id));

        if ($teaching->isEmpty()) {
            $period['reasons'][] = 'No teacher is assigned to this class\'s courses';
        } elseif ($freeTeaching->isEmpty()) {
            $period['reasons'][] = 'Every teacher of this class is teaching elsewhere then';
        }
        if ($halls->isEmpty()) {
            $period['reasons'][] = 'No usable hall is assigned to this specialty';
        } elseif ($freeHalls->isEmpty()) {
            $period['reasons'][] = 'Every hall of this specialty is in use then';
        }

        foreach ($freeTeaching as $row) {
            foreach ($freeHalls as $hall) {
                $period['options'][] = [
                    'id' => "{$row->course->id}:{$row->teacher->id}:{$hall->id}",
                    'course' => $this->courseData($row->course),
                    'teacher' => ['id' => $row->teacher->id, 'name' => $row->teacher->name],
                    'hall' => [
                        'id' => $hall->id,
                        'name' => $hall->name,
                        'capacity' => $hall->capacity,
                        'types' => $hall->types->pluck('name')->values()->all(),
                    ],
                ];
            }
        }

        return $period;
    }

    /**
     * Who can teach what: the class's active courses for the semester, each
     * with its active teachers who are assigned to the specialty.
     */
    private function teaching(string $branchId, SchoolSemester $semester, ?string $specialtyId): Collection
    {
        if (!$specialtyId) {
            return collect();
        }

        $courseIds = CourseSpecialty::where('school_branch_id', $branchId)
            ->where('specialty_id', $specialtyId)
            ->whereHas('course', fn($query) => $query->where('semester_id', $semester->semester_id)->where('status', 'active'))
            ->pluck('course_id');
        // Courses shared with other specialties are joint courses, timed on their own page.
        $jointIds = CourseSpecialty::where('school_branch_id', $branchId)
            ->whereIn('course_id', $courseIds)
            ->where('specialty_id', '!=', $specialtyId)
            ->pluck('course_id');
        $specialtyTeacherIds = TeacherSpecialty::where('school_branch_id', $branchId)
            ->where('specialty_id', $specialtyId)
            ->pluck('teacher_id');

        return TeacherCoursePreference::where('school_branch_id', $branchId)
            ->whereIn('course_id', $courseIds->diff($jointIds)->values())
            ->whereIn('teacher_id', $specialtyTeacherIds)
            ->with(['course', 'teacher' => fn($query) => $query->inBranch($branchId, 'active')])
            ->get()
            ->filter(fn($row) => $row->course && $row->teacher)
            ->unique(fn($row) => "{$row->course_id}:{$row->teacher_id}")
            ->values();
    }

    /** The specialty's halls generation can use: available and with a hall type. */
    private function halls(string $branchId, ?string $specialtyId): Collection
    {
        if (!$specialtyId) {
            return collect();
        }

        return SpecialtyHall::where('school_branch_id', $branchId)
            ->where('specialty_id', $specialtyId)
            ->with(['hall.types'])
            ->get()
            ->pluck('hall')
            ->filter(fn(?Hall $hall) => $hall && $hall->status === 'available' && $hall->types->isNotEmpty())
            ->unique('id')
            ->values();
    }

    private function courseData($course): array
    {
        return ['id' => $course->id, 'name' => $course->course_title, 'code' => $course->course_code];
    }

    private function message(string $day, int $optionCount, int $openPeriods, Collection $teaching, Collection $halls): string
    {
        $dayLabel = Text::day($day);

        return match (true) {
            $teaching->isEmpty() => "No course of this class has a teacher yet, so nothing can be placed on {$dayLabel}. Assign teachers to the courses first.",
            $halls->isEmpty() => "No usable hall is assigned to this specialty, so nothing can be placed on {$dayLabel}. Assign a hall with a hall type first.",
            $optionCount === 0 => "Every period on {$dayLabel} is taken for this class's teachers or halls. Try another day.",
            default => "{$optionCount} lesson(s) can be placed in {$openPeriods} period(s) on {$dayLabel}.",
        };
    }

    private function window(array $params, int $minutes): array
    {
        $start = Time::toMinutes($params['start_time'] ?? self::DEFAULT_START);
        $end = Time::toMinutes($params['end_time'] ?? self::DEFAULT_END);

        if ($end - $start < $minutes) {
            throw new AppException(
                'Time window is shorter than the period duration.',
                422,
                'Time Window Too Short',
                'The time window ' . Text::time(Time::toTime($start), Time::toTime($end)) . " is shorter than one {$minutes}-minute period. Choose a longer window or a shorter duration.",
                null
            );
        }

        return [$start, $end];
    }

    private function duration(string $id): PeriodDuration
    {
        $duration = PeriodDuration::find($id);

        if (!$duration || $duration->status === 'inactive' || (int) $duration->minutes <= 0) {
            throw new AppException('Period Duration not found.', 404, 'Period Duration Not Found', "We couldn't find this period duration, or it is no longer active.", null);
        }

        return $duration;
    }

    private function semester(string $branchId, string $id): SchoolSemester
    {
        return SchoolSemester::where('school_branch_id', $branchId)->with('schoolYear')->find($id)
            ?? throw new AppException('School Semester not found.', 404, 'School Semester Not Found', "We couldn't find this semester in your school.", null);
    }
}
