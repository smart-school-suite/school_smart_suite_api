<?php

namespace App\Services\Teacher;

use App\Constant\Enums\SystemState;
use App\Exceptions\AppException;
use App\Models\InstructorAvailability;
use App\Models\InstructorAvailabilitySlot;
use App\Models\SchoolBranchSetting;
use App\Models\Teacher;
use App\Schedular\SemesterTimetable\Solution\Support\Time;
use App\Services\Semester\TeacherSemesters;
use App\Services\SemesterTimetable\TimetableGenerationDispatcher;
use App\Support\Teacher\BranchTag;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * When a teacher prefers to teach in a semester of one class, for the teacher
 * app. The timetable generator (see TeacherPreferredPeriods) only gives a
 * teacher with preferred times lessons that fit inside one of them, so
 * periods that follow each other are always kept as one longer time: saved
 * apart, a two hour lesson would fit in neither.
 *
 * Times are ['day' => 'monday', 'start_time' => '08:00', 'end_time' => '10:00'].
 */
class TeacherPreferredTimes
{
    /** The teacher can choose their times. */
    public const OPEN = 'open';
    /** The school plans its timetables without them. */
    public const NOT_USED = 'not_used';
    /** Too late: the timetable is out, or the semester is over. */
    public const PUBLISHED = 'published';
    public const ENDED = 'ended';

    public const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    private const DEFAULTS = ['start' => 480, 'end' => 1020, 'period' => 60];

    public function __construct(
        private TeacherSemesters $semesters,
        private TeacherLessons $lessons,
        private TimetableGenerationDispatcher $generation,
    ) {}

    /** TeacherSemesters::classes(), each with 'preferred_times' => ['status', 'times']. */
    public function semesters(Teacher $teacher): array
    {
        $rows = $this->semesters->classes($teacher);
        $times = $this->saved($teacher)->whereIn('school_semester_id', array_column($rows, 'id'))
            ->groupBy('school_semester_id')
            ->map(fn (Collection $same) => $this->timesOf($same));
        $ignored = collect($rows)->pluck('school_branch.id')->unique()
            ->mapWithKeys(fn ($id) => [$id => $this->generation->ignoresTeacherPreference((object) ['id' => $id])]);

        return array_map(fn (array $row) => [...$row, 'preferred_times' => [
            'status' => $this->status($row, $ignored[$row['school_branch']['id']]),
            'times' => $times[$row['id']] ?? [],
        ]], $rows);
    }

    /**
     * Everything needed to choose the times of one semester:
     * [
     *   'semester' => its row of semesters(),
     *   'days', 'periods' => [['start_time', 'end_time']], the school's teaching periods,
     *   'busy' => times the teacher already has lessons while the semester runs, in any school,
     *   'copy_from' => the teacher's other semesters with times, newest first,
     * ]
     */
    public function show(Teacher $teacher, string $schoolSemesterId): array
    {
        $rows = $this->semesters($teacher);
        $semester = $this->find($rows, $schoolSemesterId);

        return [
            'semester' => $semester,
            'days' => self::DAYS,
            'periods' => array_map(fn (array $p) => [
                'start_time' => Time::toTime($p[0]),
                'end_time' => Time::toTime($p[1]),
            ], $this->periods($semester['school_branch']['id'])),
            'busy' => $this->busy($teacher, $semester, collect($rows)->keyBy('id')),
            'copy_from' => $this->copyFrom($teacher, $schoolSemesterId),
        ];
    }

    /** Replaces the teacher's times for the semester; none means they can teach at any time. */
    public function save(Teacher $teacher, string $schoolSemesterId, array $times): array
    {
        $semester = $this->find($this->semesters($teacher), $schoolSemesterId);
        $this->ensureOpen($semester);
        $branchId = $semester['school_branch']['id'];
        $times = $this->merge($times);
        $this->ensureWholePeriods($times, $this->periods($branchId));

        DB::transaction(function () use ($teacher, $schoolSemesterId, $branchId, $times) {
            // One save at a time, so two can't both add their times.
            Teacher::whereKey($teacher->id)->lockForUpdate()->value('id');

            $key = ['school_branch_id' => $branchId, 'teacher_id' => $teacher->id, 'school_semester_id' => $schoolSemesterId];
            $availability = InstructorAvailability::firstOrCreate($key);
            InstructorAvailabilitySlot::whereIn('availability_id', InstructorAvailability::where($key)->select('id'))->delete();
            foreach ($times as $time) {
                $availability->instructorAvailabilitySlot()->create([
                    'school_branch_id' => $branchId,
                    'day_of_week' => $time['day'],
                    'start_time' => $time['start_time'],
                    'end_time' => $time['end_time'],
                ]);
            }
            $availability->touch();
        });

        return ['status' => self::OPEN, 'times' => $times];
    }

    private function status(array $row, bool $ignored): string
    {
        return match (true) {
            $row['status'] === SystemState::FINISHED->value => self::ENDED,
            $row['timetable_published'] => self::PUBLISHED,
            $ignored => self::NOT_USED,
            default => self::OPEN,
        };
    }

    private function find(array $rows, string $schoolSemesterId): array
    {
        return collect($rows)->firstWhere('id', $schoolSemesterId)
            ?? throw new AppException('School semester not found for this teacher.', 404, 'Semester Not Found', "We couldn't find this semester among those you teach in.");
    }

    private function ensureOpen(array $semester): void
    {
        $reason = [
            self::ENDED => 'This semester has ended, so its preferred times can no longer be changed.',
            self::PUBLISHED => 'The timetable of this semester is already published, so your preferred times can no longer be changed.',
            self::NOT_USED => 'This school plans its timetables without teachers\' preferred times.',
        ][$semester['preferred_times']['status']] ?? null;

        if ($reason) {
            throw new AppException('Preferred times are closed.', 409, 'Preferred Times Closed', $reason);
        }
    }

    private function ensureWholePeriods(array $times, array $periods): void
    {
        $starts = array_column($periods, 0);
        $ends = array_column($periods, 1);

        foreach ($times as $time) {
            if (!in_array(Time::toMinutes($time['start_time']), $starts, true) || !in_array(Time::toMinutes($time['end_time']), $ends, true)) {
                throw new AppException(
                    'Preferred times do not match the teaching periods.',
                    422,
                    'Teaching Periods Changed',
                    'These times are not teaching periods of this school. Its school day may have changed: reload and choose again.'
                );
            }
        }
    }

    /** The school day cut into teaching periods, from App Configuration: [[start, end]] in minutes. */
    private function periods(string $branchId): array
    {
        $settings = SchoolBranchSetting::where('school_branch_id', $branchId)
            ->whereHas('settingDefination', fn ($query) => $query->whereIn('key', ['timetable.school_day_start', 'timetable.school_day_end', 'timetable.period_duration']))
            ->with('settingDefination')
            ->get()
            ->mapWithKeys(fn (SchoolBranchSetting $setting) => [$setting->settingDefination->key => $setting->value]);

        $start = Time::toMinutes((string) ($settings['timetable.school_day_start'] ?? ''));
        $end = Time::toMinutes((string) ($settings['timetable.school_day_end'] ?? ''));
        // Missing or unreadable settings: the usual school day, so choosing keeps working.
        if ($start === null || $end === null || $start >= $end) {
            [$start, $end] = [self::DEFAULTS['start'], self::DEFAULTS['end']];
        }
        $length = (int) ($settings['timetable.period_duration'] ?? 0);
        if ($length < 15 || $length > $end - $start) {
            $length = min(self::DEFAULTS['period'], $end - $start);
        }

        // What is left of the day after the last whole period can't hold a lesson.
        return array_map(fn (int $from) => [$from, $from + $length], range($start, $end - $length, $length));
    }

    /** Lessons of the teacher, in all their schools, on weeks this semester runs. */
    private function busy(Teacher $teacher, array $semester, Collection $rows): array
    {
        $overlaps = function (array $class) use ($semester, $rows) {
            $other = $rows->get($class['school_semester_id']);

            return $other && $other['id'] !== $semester['id']
                && $other['start_date'] && $other['end_date'] && $semester['start_date'] && $semester['end_date']
                && $other['start_date'] <= $semester['end_date'] && $other['end_date'] >= $semester['start_date'];
        };

        return $this->merge(
            $this->semesters->branches($teacher)
                ->flatMap(fn (Teacher $inBranch) => $this->lessons->forTeacher($inBranch))
                ->filter(fn (array $lesson) => collect($lesson['classes'])->contains($overlaps))
                ->all()
        );
    }

    private function copyFrom(Teacher $teacher, string $exceptId): array
    {
        $tags = [];

        return $this->saved($teacher)
            ->where('school_semester_id', '!=', $exceptId)
            ->filter(fn (InstructorAvailability $a) => $a->schoolSemester && $a->instructorAvailabilitySlot->isNotEmpty())
            ->groupBy('school_semester_id')
            ->map(function (Collection $same, string $id) use (&$tags) {
                $semester = $same->first()->schoolSemester;

                return [
                    'id' => $id,
                    'semester_name' => $semester->semester?->name,
                    'school_year' => $semester->schoolYear?->systemAcademicYear?->name,
                    'start_date' => $semester->start_date,
                    ...TeacherLessons::classOf($semester->schoolYear?->specialty),
                    'school_branch' => $tags[$semester->school_branch_id] ??= BranchTag::for($semester->school_branch_id),
                    'times' => $this->timesOf($same),
                ];
            })
            ->sortByDesc('start_date')
            ->values()
            ->all();
    }

    private function saved(Teacher $teacher): Collection
    {
        return InstructorAvailability::where('teacher_id', $teacher->id)
            ->with(['instructorAvailabilitySlot', 'schoolSemester.semester', 'schoolSemester.schoolYear.specialty.level', 'schoolSemester.schoolYear.systemAcademicYear'])
            ->get();
    }

    private function timesOf(Collection $availabilities): array
    {
        return $this->merge($availabilities->flatMap(fn (InstructorAvailability $a) => $a->instructorAvailabilitySlot)
            ->map(fn (InstructorAvailabilitySlot $slot) => ['day' => $slot->day_of_week, 'start_time' => $slot->start_time, 'end_time' => $slot->end_time])
            ->all());
    }

    /** In week order, with times that touch or overlap joined into one. */
    private function merge(array $times): array
    {
        $merged = [];
        $byDay = collect($times)->groupBy(fn ($time) => strtolower($time['day']));

        foreach (self::DAYS as $day) {
            $ranges = [];
            $sorted = $byDay->get($day, collect())
                ->map(fn ($time) => [Time::toMinutes($time['start_time']), Time::toMinutes($time['end_time'])])
                ->sort()
                ->values();
            foreach ($sorted as [$start, $end]) {
                $last = array_key_last($ranges);
                if ($last !== null && $start <= $ranges[$last][1]) {
                    $ranges[$last][1] = max($ranges[$last][1], $end);
                } else {
                    $ranges[] = [$start, $end];
                }
            }
            foreach ($ranges as [$start, $end]) {
                $merged[] = ['day' => $day, 'start_time' => Time::toTime($start), 'end_time' => Time::toTime($end)];
            }
        }

        return $merged;
    }
}
