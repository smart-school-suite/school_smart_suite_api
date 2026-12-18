<?php

namespace App\Schedular\SemesterTimetable\Placement\Indexes;
use App\Schedular\SemesterTimetable\Placement\Support\TimeHelper;

class PlacementIndex
{
    private array $courseTeachers = [];
    private array $teacherPreferences = [];
    private array $teacherBusy = [];
    private array $hallBusy = [];
    private array $halls = [];
    /** Most teaching minutes a week per teacher (teacher_weekly_hours, soft). */
    private ?int $weeklyMaxMinutes = null;
    private array $weeklyMaxMinutesFor = [];
    /** Most teaching minutes a day per teacher (teacher_daily_hours, soft). */
    private ?int $dailyMaxMinutes = null;
    private array $dailyMaxMinutesFor = [];
    /** Most periods of a course a day (course_daily_frequency, soft). */
    private ?int $courseDailyMax = null;
    private array $courseDailyMaxFor = [];
    /** Periods each course has on each day so far: [course_id][day] => count. */
    private array $courseDayCount = [];
    /** Teaching minutes not in teacherBusy, such as joint course slots already in the grid, by day. */
    private array $extraMinutes = [];

    public static function fromPayload(array $requestPayload): self
    {
        $index = new self();
        $index->hydrate($requestPayload);
        return $index;
    }

    private function hydrate(array $requestPayload): void
    {
        foreach ($requestPayload['teacher_courses'] ?? [] as $tc) {
            $this->courseTeachers[$tc['course_id']][] = $tc['teacher_id'];
        }

        foreach ($requestPayload['teacher_preferred_periods'] ?? [] as $tp) {
            $this->teacherPreferences[$tp['teacher_id']][] = [
                'day'   => strtolower($tp['day']),
                'start' => TimeHelper::toMinutes($tp['start_time']),
                'end'   => TimeHelper::toMinutes($tp['end_time']),
            ];
        }

        foreach ($requestPayload['teacher_busy_periods'] ?? [] as $tb) {
            $this->teacherBusy[$tb['teacher_id']][] = [
                'day'    => strtolower($tb['day']),
                'start'  => TimeHelper::toMinutes($tb['start_time']),
                'end'    => TimeHelper::toMinutes($tb['end_time']),
                'placed' => false,
            ];
        }

        foreach ($requestPayload['hall_busy_periods'] ?? [] as $hb) {
            $this->hallBusy[$hb['hall_id']][] = [
                'day'    => strtolower($hb['day']),
                'start'  => TimeHelper::toMinutes($hb['start_time']),
                'end'    => TimeHelper::toMinutes($hb['end_time']),
                'placed' => false,
            ];
        }

        foreach ($requestPayload['halls'] ?? [] as $hall) {
            $this->halls[$hall['hall_id']] = $hall;
        }

        [$this->weeklyMaxMinutes, $this->weeklyMaxMinutesFor] = self::limits($requestPayload['soft_constraints']['teacher_weekly_hours'] ?? null);
        [$this->dailyMaxMinutes, $this->dailyMaxMinutesFor] = self::limits($requestPayload['soft_constraints']['teacher_daily_hours'] ?? null);

        $frequency = $requestPayload['soft_constraints']['course_daily_frequency'] ?? null;
        if (is_array($frequency)) {
            $this->courseDailyMax = is_numeric($frequency['max_frequency'] ?? null) ? (int) $frequency['max_frequency'] : null;
            foreach ($frequency['course_exceptions'] ?? [] as $exception) {
                if (!empty($exception['course_id']) && is_numeric($exception['max_frequency'] ?? null)) {
                    $this->courseDailyMaxFor[$exception['course_id']] = (int) $exception['max_frequency'];
                }
            }
        }
    }

    /** {max_hours, teacher_exceptions} as [default minutes, [teacher_id => minutes]]. */
    private static function limits(mixed $config): array
    {
        if (!is_array($config)) {
            return [null, []];
        }

        $byTeacher = [];
        foreach ($config['teacher_exceptions'] ?? [] as $exception) {
            if (!empty($exception['teacher_id']) && is_numeric($exception['max_hours'] ?? null)) {
                $byTeacher[$exception['teacher_id']] = (int) round($exception['max_hours'] * 60);
            }
        }

        return [is_numeric($config['max_hours'] ?? null) ? (int) round($config['max_hours'] * 60) : null, $byTeacher];
    }

    // ─── Grow (called by PlacementEngine after each commit) ───────────────

    public function commitTeacherPeriod(string $teacherId, string $day, int $start, int $end): void
    {
        $this->teacherBusy[$teacherId][] = [
            'day'    => $day,
            'start'  => $start,
            'end'    => $end,
            'placed' => true,
        ];
    }

    public function commitHallPeriod(string $hallId, string $day, int $start, int $end): void
    {
        $this->hallBusy[$hallId][] = [
            'day'    => $day,
            'start'  => $start,
            'end'    => $end,
            'placed' => true,
        ];
    }

    /** Counts teaching the teacher already has that placement did not add (joint course slots). */
    public function countTeacherMinutes(string $teacherId, string $day, int $minutes): void
    {
        $day = strtolower($day);
        $this->extraMinutes[$teacherId][$day] = ($this->extraMinutes[$teacherId][$day] ?? 0) + $minutes;
    }

    /** Counts a period of the course on the day (placed, or a joint slot already in the grid). */
    public function commitCoursePeriod(string $courseId, string $day): void
    {
        $day = strtolower($day);
        $this->courseDayCount[$courseId][$day] = ($this->courseDayCount[$courseId][$day] ?? 0) + 1;
    }

    // ─── Queries ──────────────────────────────────────────────────────────

    /** Most periods of the course a day, or null when there is no limit. */
    public function courseDailyMax(string $courseId): ?int
    {
        return $this->courseDailyMaxFor[$courseId] ?? $this->courseDailyMax;
    }

    public function coursePeriodsOnDay(string $courseId, string $day): int
    {
        return $this->courseDayCount[$courseId][strtolower($day)] ?? 0;
    }

    /** Most teaching minutes the teacher may have in the week, or null when there is no limit. */
    public function teacherWeeklyMaxMinutes(string $teacherId): ?int
    {
        return $this->weeklyMaxMinutesFor[$teacherId] ?? $this->weeklyMaxMinutes;
    }

    /**
     * Teaching minutes of the teacher across the week: busy periods elsewhere
     * (other timetables, joint courses), lessons placed so far and joint slots.
     */
    public function teacherWeekMinutes(string $teacherId): int
    {
        $total = array_sum($this->extraMinutes[$teacherId] ?? []);
        foreach ($this->teacherBusy[$teacherId] ?? [] as $period) {
            $total += $period['end'] - $period['start'];
        }
        return $total;
    }

    public function courseTeachers(): array
    {
        return $this->courseTeachers;
    }

    public function halls(): array
    {
        return $this->halls;
    }

    public function teacherPreferences(string $teacherId): array
    {
        return $this->teacherPreferences[$teacherId] ?? [];
    }

    public function teacherBusy(string $teacherId): array
    {
        return $this->teacherBusy[$teacherId] ?? [];
    }

    public function hallBusy(string $hallId): array
    {
        return $this->hallBusy[$hallId] ?? [];
    }

    /** Most teaching minutes the teacher may have in a day, or null when there is no limit. */
    public function teacherDailyMaxMinutes(string $teacherId): ?int
    {
        return $this->dailyMaxMinutesFor[$teacherId] ?? $this->dailyMaxMinutes;
    }

    /** Teaching minutes of the teacher on the day: busy elsewhere, placed so far and joint slots. */
    public function teacherDayMinutes(string $teacherId, string $day): int
    {
        $day = strtolower($day);

        return $this->teacherBusyMinutesOnDay($teacherId, $day) + ($this->extraMinutes[$teacherId][$day] ?? 0);
    }

    /**
     * Total busy minutes for a teacher on a specific day.
     * Counts both payload-seeded and placement-grown periods.
     */
    public function teacherBusyMinutesOnDay(string $teacherId, string $day): int
    {
        return $this->sumMinutesOnDay($this->teacherBusy[$teacherId] ?? [], $day);
    }

    /**
     * Total busy minutes for a hall on a specific day.
     * Counts both payload-seeded and placement-grown periods.
     */
    public function hallBusyMinutesOnDay(string $hallId, string $day): int
    {
        return $this->sumMinutesOnDay($this->hallBusy[$hallId] ?? [], $day);
    }

    private function sumMinutesOnDay(array $periods, string $day): int
    {
        $total = 0;
        foreach ($periods as $period) {
            if ($period['day'] === $day) {
                $total += $period['end'] - $period['start'];
            }
        }
        return $total;
    }
}
