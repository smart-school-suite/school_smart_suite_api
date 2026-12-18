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
    /** Teaching minutes not in teacherBusy, such as joint course slots already in the grid. */
    private array $extraWeekMinutes = [];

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

        $weekly = $requestPayload['soft_constraints']['teacher_weekly_hours'] ?? null;
        if (is_array($weekly)) {
            if (is_numeric($weekly['max_hours'] ?? null)) {
                $this->weeklyMaxMinutes = (int) round($weekly['max_hours'] * 60);
            }
            foreach ($weekly['teacher_exceptions'] ?? [] as $exception) {
                if (!empty($exception['teacher_id']) && is_numeric($exception['max_hours'] ?? null)) {
                    $this->weeklyMaxMinutesFor[$exception['teacher_id']] = (int) round($exception['max_hours'] * 60);
                }
            }
        }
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
    public function countTeacherMinutes(string $teacherId, int $minutes): void
    {
        $this->extraWeekMinutes[$teacherId] = ($this->extraWeekMinutes[$teacherId] ?? 0) + $minutes;
    }

    // ─── Queries ──────────────────────────────────────────────────────────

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
        $total = $this->extraWeekMinutes[$teacherId] ?? 0;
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
