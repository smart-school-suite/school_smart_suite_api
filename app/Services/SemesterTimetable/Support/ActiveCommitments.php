<?php

namespace App\Services\SemesterTimetable\Support;

use App\Models\Course\JointCourseSlot;
use App\Models\SchoolSemester;
use App\Models\SemesterTimetable\SemesterTimetableSlot;
use App\Models\SemesterTimetable\SemesterTimetableVersion;
use App\Schedular\SemesterTimetable\Solution\Support\Time;
use App\Support\Teacher\TeacherSharing;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class ActiveCommitments
{
    public function timetableLessons(
        string $schoolBranchId,
        ?string $exceptSemesterId = null,
        ?string $onlySemesterId = null,
        ?string $day = null,
        array $teacherIds = [],
        array $hallIds = [],
        array $exceptSemesterIds = [],
    ): Collection {
        return SemesterTimetableSlot::where('school_branch_id', $schoolBranchId)
            ->where('break', false)
            ->when($day, fn($query) => $query->where('day_of_week', strtolower($day)))
            ->when($teacherIds || $hallIds, fn($query) => $query->where(fn($resource) => $resource
                ->when($teacherIds, fn($q) => $q->orWhereIn('teacher_id', $teacherIds))
                ->when($hallIds, fn($q) => $q->orWhereIn('hall_id', $hallIds))))
            ->whereHas('semesterTimetableVersion', fn($query) => $query->active()
                ->when($exceptSemesterId, fn($q) => $q->where('school_semester_id', '!=', $exceptSemesterId))
                ->when($exceptSemesterIds, fn($q) => $q->whereNotIn('school_semester_id', $exceptSemesterIds))
                ->when($onlySemesterId, fn($q) => $q->where('school_semester_id', $onlySemesterId)))
            ->with(['course', 'teacher', 'hall', 'semesterTimetableVersion.schoolSemester.semester'])
            ->get()
            ->map(fn(SemesterTimetableSlot $slot) => self::normalize([
                'day' => strtolower($slot->day_of_week),
                'start_time' => $slot->start_time,
                'end_time' => $slot->end_time,
                'teacher_id' => $slot->teacher_id,
                'teacher_name' => $slot->teacher?->name,
                'course_id' => $slot->course_id,
                'course_name' => $slot->course?->course_title,
                'hall_id' => $slot->hall_id,
                'hall_name' => $slot->hall?->name,
                'source' => self::sourceLabel($slot->semesterTimetableVersion),
                'school_semester_id' => $slot->semesterTimetableVersion?->school_semester_id,
            ], 'regular'))
            ->filter()
            ->values();
    }

    public function jointCourseSlots(
        string $schoolBranchId,
        ?string $sharedWithSemesterId = null,
        ?string $day = null,
        array $teacherIds = [],
        array $hallIds = [],
        bool $onlySharedWithSemester = false,
    ): Collection {
        return JointCourseSlot::where('school_branch_id', $schoolBranchId)
            ->when($day, fn($query) => $query->where('day', strtolower($day)))
            ->when($teacherIds || $hallIds, fn($query) => $query->where(fn($resource) => $resource
                ->when($teacherIds, fn($q) => $q->orWhereIn('teacher_id', $teacherIds))
                ->when($hallIds, fn($q) => $q->orWhereIn('hall_id', $hallIds))))
            ->whereHas('semesterJointCourse.semesterJointCourseRef.schoolSemester', fn($query) => $query->stillRunning())
            ->when($onlySharedWithSemester && $sharedWithSemesterId, fn($query) => $query
                ->whereHas('semesterJointCourse.semesterJointCourseRef', fn($q) => $q->where('school_semester_id', $sharedWithSemesterId)))
            ->with(['teacher', 'hall', 'semesterJointCourse.course', 'semesterJointCourse.semesterJointCourseRef'])
            ->get()
            ->map(fn(JointCourseSlot $slot) => self::normalize([
                'day' => strtolower($slot->day),
                'start_time' => $slot->start_time,
                'end_time' => $slot->end_time,
                'teacher_id' => $slot->teacher_id,
                'teacher_name' => $slot->teacher?->name,
                'course_id' => $slot->semesterJointCourse?->course_id,
                'course_name' => $slot->semesterJointCourse?->course?->course_title,
                'hall_id' => $slot->hall_id,
                'hall_name' => $slot->hall?->name,
                'source' => 'Joint course',
                'shared_with_semester' => $sharedWithSemesterId
                    && ($slot->semesterJointCourse?->semesterJointCourseRef->contains('school_semester_id', $sharedWithSemesterId) ?? false),
            ], 'joint'))
            ->filter()
            ->values();
    }

    /**
     * When teachers teach in other branches, during the given semesters.
     *
     * A teacher works in several branches but can only be in one place, so
     * these count like the branch's own commitments. Only what matters for
     * that is returned: the time, and where in words the branch may see (see
     * TeacherSharing), never the other branch's course, hall or class.
     *
     * Weekly lessons only clash if both semesters have that weekday in
     * common: a semester that ends before this one starts blocks nothing.
     *
     * @param array<int, string> $duringSemesterIds this branch's semesters being scheduled
     */
    public function teacherLessonsElsewhere(
        string $schoolBranchId,
        array $teacherIds,
        array $duringSemesterIds,
        ?string $day = null,
    ): Collection {
        $teacherIds = array_values(array_unique(array_filter($teacherIds)));
        $semesters = $teacherIds ? SchoolSemester::whereIn('id', $duringSemesterIds)->get(['id', 'start_date', 'end_date']) : collect();
        if ($semesters->isEmpty()) {
            return collect();
        }

        $duringThese = fn($query) => $query->stillRunning()->where(function ($dates) use ($semesters) {
            foreach ($semesters as $semester) {
                $dates->orWhere(fn($q) => $q
                    ->whereDate('start_date', '<=', Carbon::parse($semester->end_date)->toDateString())
                    ->whereDate('end_date', '>=', Carbon::parse($semester->start_date)->toDateString()));
            }
        });
        $columns = 'id,start_date,end_date';

        $lessons = SemesterTimetableSlot::whereIn('teacher_id', $teacherIds)
            ->where('school_branch_id', '!=', $schoolBranchId)
            ->where('break', false)
            ->when($day, fn($query) => $query->where('day_of_week', strtolower($day)))
            ->whereHas('semesterTimetableVersion', fn($query) => $query->active()->whereHas('schoolSemester', $duringThese))
            ->with(['teacher:id,name', 'semesterTimetableVersion:id,school_semester_id', "semesterTimetableVersion.schoolSemester:{$columns}"])
            ->get(['id', 'school_branch_id', 'teacher_id', 'version_id', 'day_of_week', 'start_time', 'end_time'])
            ->map(fn(SemesterTimetableSlot $slot) => [$slot, $slot->day_of_week, collect([$slot->semesterTimetableVersion->schoolSemester])]);

        $jointLessons = JointCourseSlot::whereIn('teacher_id', $teacherIds)
            ->where('school_branch_id', '!=', $schoolBranchId)
            ->when($day, fn($query) => $query->where('day', strtolower($day)))
            ->whereHas('semesterJointCourse.semesterJointCourseRef.schoolSemester', $duringThese)
            ->with(['teacher:id,name', "semesterJointCourse.semesterJointCourseRef.schoolSemester:{$columns}"])
            ->get()
            ->map(fn(JointCourseSlot $slot) => [$slot, $slot->day, $slot->semesterJointCourse->semesterJointCourseRef->pluck('schoolSemester')->filter()]);

        $lessons = $lessons->concat($jointLessons)
            ->filter(fn(array $lesson) => $lesson[2]->contains(
                fn(SchoolSemester $theirs) => $semesters->contains(fn(SchoolSemester $ours) => $this->shareWeekday($ours, $theirs, $lesson[1]))
            ));
        $labels = TeacherSharing::labels($schoolBranchId, $lessons->map(fn(array $lesson) => $lesson[0]->school_branch_id));

        return $lessons
            ->map(fn(array $lesson) => self::normalize([
                'day' => strtolower($lesson[1]),
                'start_time' => $lesson[0]->start_time,
                'end_time' => $lesson[0]->end_time,
                'teacher_id' => $lesson[0]->teacher_id,
                'teacher_name' => $lesson[0]->teacher?->name,
                'course_name' => 'a class',
                'source' => $labels[$lesson[0]->school_branch_id],
            ], 'other_branch'))
            ->filter()
            ->values();
    }

    /** Whether the weekday falls, from today on, in a period both semesters run. */
    private function shareWeekday(SchoolSemester $ours, SchoolSemester $theirs, string $day): bool
    {
        $start = collect([$ours->start_date, $theirs->start_date])->map(fn($date) => Carbon::parse($date)->startOfDay())->push(now()->startOfDay())->max();
        $end = collect([$ours->end_date, $theirs->end_date])->map(fn($date) => Carbon::parse($date)->startOfDay())->min();

        for ($date = $start->copy(), $i = 0; $i < 7 && $date->lte($end); $i++, $date->addDay()) {
            if (strtolower($date->englishDayOfWeek) === strtolower($day)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Teacher and hall busy periods for generating a semester's timetable, in
     * the shape the scheduler reads (teacher_busy_periods / hall_busy_periods).
     *
     * Busy = lessons in the active timetables of other running semesters, plus
     * joint course slots this semester does not share, plus what the teachers
     * teach in other branches while this semester runs. The semester's own
     * active timetable is left out because it is the one being regenerated,
     * and occurrences of its required joint periods are left out because the
     * grid already holds them (counting them again would double teacher hours).
     */
    public function busyPeriodsForGeneration(
        string $schoolBranchId,
        string $schoolSemesterId,
        array $teacherIds,
        array $hallIds,
        array $requiredJointPeriods = [],
    ): array {
        $teacherIds = array_values(array_filter($teacherIds));
        $hallIds = array_values(array_filter($hallIds));

        if (!$teacherIds && !$hallIds) {
            return ['teacher_busy_periods' => [], 'hall_busy_periods' => []];
        }

        $required = collect($requiredJointPeriods)
            ->map(fn(array $period) => self::normalize($period, 'joint'))
            ->filter();

        $isRequiredOccurrence = fn(array $slot) => $required->contains(
            fn(array $period) => $period['course_id'] === $slot['course_id']
                && $period['day'] === $slot['day']
                && $period['start'] === $slot['start']
                && $period['end'] === $slot['end']
        );

        $busy = $this->timetableLessons($schoolBranchId, exceptSemesterId: $schoolSemesterId, teacherIds: $teacherIds, hallIds: $hallIds)
            ->concat(
                $this->jointCourseSlots($schoolBranchId, sharedWithSemesterId: $schoolSemesterId, teacherIds: $teacherIds, hallIds: $hallIds)
                    ->reject(fn(array $slot) => $slot['shared_with_semester'])
            )
            ->reject($isRequiredOccurrence)
            ->concat($this->teacherLessonsElsewhere($schoolBranchId, $teacherIds, [$schoolSemesterId]));

        $period = fn(array $slot) => [
            'day' => $slot['day'],
            'start_time' => $slot['start_time'],
            'end_time' => $slot['end_time'],
        ];

        return [
            'teacher_busy_periods' => $busy
                ->filter(fn(array $slot) => in_array($slot['teacher_id'], $teacherIds, true))
                ->map(fn(array $slot) => [...$period($slot), 'teacher_id' => $slot['teacher_id'], 'teacher_name' => $slot['teacher_name'] ?? null])
                ->unique(fn(array $slot) => implode('|', [$slot['teacher_id'], $slot['day'], $slot['start_time'], $slot['end_time']]))
                ->values()
                ->all(),
            'hall_busy_periods' => $busy
                ->filter(fn(array $slot) => in_array($slot['hall_id'], $hallIds, true))
                ->map(fn(array $slot) => [...$period($slot), 'hall_id' => $slot['hall_id'], 'hall_name' => $slot['hall_name'] ?? null])
                ->unique(fn(array $slot) => implode('|', [$slot['hall_id'], $slot['day'], $slot['start_time'], $slot['end_time']]))
                ->values()
                ->all(),
        ];
    }

    public static function normalize(array $slot, string $type): ?array
    {
        $start = Time::toMinutes((string) ($slot['start_time'] ?? ''));
        $end = Time::toMinutes((string) ($slot['end_time'] ?? ''));

        if ($start === null || $end === null || $end <= $start || empty($slot['day']) || $type === 'free') {
            return null;
        }

        return [
            ...$slot,
            'type' => $type,
            'start' => $start,
            'end' => $end,
            'start_time' => Time::toTime($start),
            'end_time' => Time::toTime($end),
            'teacher_id' => $slot['teacher_id'] ?? null,
            'course_id' => $slot['course_id'] ?? null,
            'hall_id' => $slot['hall_id'] ?? null,
        ];
    }

    public static function sourceLabel(?SemesterTimetableVersion $version): string
    {
        $semester = $version?->schoolSemester?->semester?->name;

        return trim(($version?->label ?? 'An active timetable') . ($semester ? " of {$semester}" : ''));
    }
}
