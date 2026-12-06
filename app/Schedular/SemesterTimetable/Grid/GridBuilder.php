<?php

namespace App\Schedular\SemesterTimetable\Grid;

use App\Constant\Constraint\SemesterTimetable\Course\RequiredJointCourse;
use App\Constant\Constraint\SemesterTimetable\Schedule\BreakPeriod as BreakPeriodConstraint;
use App\Constant\Constraint\SemesterTimetable\Schedule\PeriodDuration as PeriodDurationConstraint;
use App\Constant\Violation\SemesterTimetable\Schedule\BreakPeriod  as BreakPeriodViolation;
use App\Constant\Violation\SemesterTimetable\Schedule\OperationalPeriod as OperationalPeriodViolation;
use App\Constant\Violation\SemesterTimetable\Schedule\PeriodDuration as PeriodDurationViolation;
use App\Schedular\SemesterTimetable\Core\State;
use App\Schedular\SemesterTimetable\DTO\GridSlotDTO;
use App\Schedular\SemesterTimetable\Exceptions\HardConstraintFailureException;

class GridBuilder
{
    public function buildGrid(State $state, array $requestPayload): void
    {
        $constraints = $this->extractConstraints($requestPayload);
        $this->validateConstraints($constraints, $state);

        $grid = [];
        foreach ($constraints['opDays'] as $rawDay) {
            $day = strtolower($rawDay);
            foreach ($this->buildDaySlots($day, $constraints) as $slot) {
                $grid[] = $slot;
            }
        }

        $state->grid = $grid;
    }
    public function extractConstraints(array $requestPayload): array
    {
        $hc = $requestPayload['hard_constraints'] ?? [];

        return [
            'opStartTime'     => $hc['operational_period']['start_time']      ?? '08:00',
            'opEndTime'       => $hc['operational_period']['end_time']         ?? '17:00',
            'opDays'          => $hc["operational_period"]["operational_days"] ?? [],
            'opDayExceptions' => $this->indexByDay(
                $hc['operational_period']['day_exceptions'] ?? []
            ),

            'periodDuration'  => (int) ($hc['schedule_period_duration_minutes']['duration_minutes'] ?? 60),
            'pdExceptions'    => $this->indexByDay(
                $hc['schedule_period_duration_minutes']['day_exceptions'] ?? [],
                valueKey: 'duration_minutes'
            ),

            'bpStartTime'     => $hc['break_period']['start_time']          ?? null,
            'bpEndTime'       => $hc['break_period']['end_time']            ?? null,
            'noBp'            => $hc['break_period']['no_break_exceptions'] ?? false,
            'bpDayExceptions' => $this->indexByDay(
                $hc['break_period']['day_exceptions'] ?? []
            ),

            // Every break of each day (main break + additional breaks).
            'breakSchedule'   => BreakSchedule::fromHardConstraints($hc),

            'jointCourses'    => $this->indexByDay(
                $hc['required_joint_course_periods'] ?? [],
                valueKey: null,
                groupMultiple: true
            ),
        ];
    }
    public function validateConstraints(array $constraints, State $state): void
    {
        $state->violations["hard"] = [
            ...$this->validatePeriodDurations($constraints),
            ...$this->validateBreakPeriods($constraints),
            ...$this->validateJointCourses($constraints),
        ];
        if (!empty($state->violations["hard"])) {
            throw new HardConstraintFailureException();
        }
    }
    public function validatePeriodDurations(array $constraints): array
    {
        $reasons = [];

        foreach ($constraints['opDays'] as $rawDay) {
            $day      = strtolower($rawDay);
            $window   = $this->resolveOperationalWindow($day, $constraints);
            $duration = $this->resolvePeriodDuration($day, $constraints);
            $span     = $window['end'] - $window['start'];

            if ($span >= $duration && empty($this->dayLayout($day, $constraints)['periods'])) {
                // The day is long enough, but its breaks leave no stretch a full period fits in.
                $reasons[] = [
                    'constraint_failed' => [
                        'key'      => PeriodDurationConstraint::KEY,
                        'day'      => $day,
                        'duration' => $duration,
                    ],
                    'blockers' => array_map(fn(array $break) => [
                        'key'        => BreakPeriodViolation::KEY,
                        'start_time' => $this->toTime($break['start']),
                        'end_time'   => $this->toTime($break['end']),
                        'day'        => $day,
                    ], $this->resolveBreakWindows($day, $constraints)),
                ];
                continue;
            }

            if ($span < $duration) {
                $reasons[] = [
                    'constraint_failed' => [
                        'key'      => PeriodDurationConstraint::KEY,
                        'day'      => $day,
                        'duration' => $duration,
                    ],
                    'blockers' => [
                        [
                            'key' => OperationalPeriodViolation::KEY,
                            'start_time' => $this->toTime($window['start']),
                            'end_time'   => $this->toTime($window['end']),
                            'day'        => $day,
                        ]
                    ],
                ];
            }
        }

        return $reasons;
    }
    public function validateBreakPeriods(array $constraints): array
    {
        $reasons = [];

        foreach ($constraints['opDays'] as $rawDay) {
            $day   = strtolower($rawDay);
            $opWin = $this->resolveOperationalWindow($day, $constraints);

            foreach ($this->resolveBreakWindows($day, $constraints) as $breakWin) {
                // A break partly outside the school day is clipped; one entirely outside it is an error.
                if ($this->overlapsBreak($opWin['start'], $opWin['end'], $breakWin)) {
                    continue;
                }

                $reasons[] = [
                    'constraint_failed' => [
                        'key'        => BreakPeriodConstraint::KEY,
                        'day'        => $day,
                        'start_time' => $this->toTime($breakWin['start']),
                        'end_time'   => $this->toTime($breakWin['end']),
                    ],
                    'blockers' => [
                        [
                            'key' => OperationalPeriodViolation::KEY,
                            'start_time' => $this->toTime($opWin['start']),
                            'end_time'   => $this->toTime($opWin['end']),
                            "day"        => $day,
                        ]
                    ],
                ];
            }
        }

        return $reasons;
    }
    public function validateJointCourses(array $constraints): array
    {
        $reasons = [];

        foreach ($constraints['jointCourses'] as $day => $courses) {
            $opWin     = $this->resolveOperationalWindow($day, $constraints);
            $breakWins = $this->resolveBreakWindows($day, $constraints);

            foreach ($courses as $jc) {
                $jcStart    = $this->toMinutes($jc['start_time']);
                $jcEnd      = $this->toMinutes($jc['end_time']);
                $jcDuration = $jcEnd - $jcStart;
                $violations = [];

                if ($jcStart < $opWin['start'] || $jcEnd > $opWin['end']) {
                    $violations[] = [
                        'key'     => OperationalPeriodViolation::KEY,
                        'start_time' => $this->toTime($opWin['start']),
                        'end_time'   => $this->toTime($opWin['end']),
                        "day"        => $day,

                    ];
                }

                $overlappedBreaks = array_filter($breakWins, fn(array $breakWin) => $this->overlapsBreak($jcStart, $jcEnd, $breakWin));
                foreach ($overlappedBreaks as $breakWin) {
                    $violations[] = [
                        'key'     => BreakPeriodViolation::KEY,
                        'start_time' => $this->toTime($breakWin['start']),
                        'end_time'   => $this->toTime($breakWin['end']),
                        "day"        => $day,

                    ];
                }

                if (!$this->fitsWholePeriods($day, $jcStart, $jcEnd, $constraints)) {
                    $violations[] = [
                        'key'      => PeriodDurationViolation::KEY,
                        'expected_duration' => $this->resolvePeriodDuration($day, $constraints),
                        'actual_duration'   => $jcDuration,
                        "day"               => $day,

                    ];
                }

                if (!empty($violations)) {
                    $reasons[] = [
                        'constraint_failed' => [
                            'key'        => RequiredJointCourse::KEY,
                            'day'        => $day,
                            'course_id'  => $jc['course_id']  ?? null,
                            'teacher_id' => $jc['teacher_id'] ?? null,
                            'hall_id'    => $jc['hall_id']    ?? null,
                            'start_time' => $jc['start_time'],
                            'end_time'   => $jc['end_time'],
                        ],
                        'blockers' => $violations,
                    ];
                }
            }
        }
        return $reasons;
    }
    /**
     * A joint course must cover whole generated periods: start where a period
     * starts and end where one ends, with nothing but whole periods between.
     * Times outside the day or over a break are reported by their own checks.
     */
    private function fitsWholePeriods(string $day, int $start, int $end, array $constraints): bool
    {
        $opWindow = $this->resolveOperationalWindow($day, $constraints);
        $duration = $this->resolvePeriodDuration($day, $constraints);

        if ($end <= $start || ($end - $start) % $duration !== 0) {
            return false;
        }

        if ($start < $opWindow['start'] || $end > $opWindow['end']) {
            return true;
        }

        foreach ($this->resolveBreakWindows($day, $constraints) as $breakWindow) {
            if ($this->overlapsBreak($start, $end, $breakWindow)) {
                return true;
            }
        }

        $periods = collect($this->dayLayout($day, $constraints)['periods']);

        return $periods->contains(fn(array $period) => $period['start'] === $start)
            && $periods->contains(fn(array $period) => $period['end'] === $end);
    }

    /**
     * The day's periods and breaks: breaks stay at their clock times and
     * full periods fill the time around them (DayPeriodGenerator).
     */
    public function buildDaySlots(string $day, array $constraints): array
    {
        $layout = $this->dayLayout($day, $constraints);
        $slots = [];

        foreach ($layout['periods'] as $period) {
            $slots[] = $this->makeSlot($day, $period['start'], $period['end'], GridSlotDTO::TYPE_REGULAR);
        }
        foreach ($layout['breaks'] as $break) {
            $slots[] = $this->makeSlot($day, $break['start'], $break['end'], GridSlotDTO::TYPE_BREAK);
        }

        usort($slots, fn(GridSlotDTO $a, GridSlotDTO $b) => strcmp($a->start_time, $b->start_time));

        return $this->overlayJointCourses($slots, $day, $constraints['jointCourses']);
    }

    /** @return array{periods: array, breaks: array, idle: array} the generated layout of a day, in minutes */
    public function dayLayout(string $day, array $constraints): array
    {
        $opWindow = $this->resolveOperationalWindow($day, $constraints);

        return app(DayPeriodGenerator::class)->generate(
            $opWindow['start'],
            $opWindow['end'],
            $this->resolvePeriodDuration($day, $constraints),
            $this->resolveBreakWindows($day, $constraints),
        );
    }

    public function resolveOperationalWindow(string $day, array $constraints): array
    {
        if (isset($constraints['opDayExceptions'][$day])) {
            $ex = $constraints['opDayExceptions'][$day];
            return [
                'start' => $this->toMinutes($ex['start_time']),
                'end'   => $this->toMinutes($ex['end_time']),
            ];
        }

        return [
            'start' => $this->toMinutes($constraints['opStartTime']),
            'end'   => $this->toMinutes($constraints['opEndTime']),
        ];
    }
    public function resolvePeriodDuration(string $day, array $constraints): int
    {
        return isset($constraints['pdExceptions'][$day])
            ? (int) $constraints['pdExceptions'][$day]
            : (int) $constraints['periodDuration'];
    }

    /** @return array<int, array{start: int, end: int, name: string}> every break of the day, in minutes */
    public function resolveBreakWindows(string $day, array $constraints): array
    {
        $schedule = $constraints['breakSchedule'] ?? BreakSchedule::fromHardConstraints([]);

        return $schedule->minutesFor($day);
    }

    /** The main break of the day, kept for callers that read a single break. */
    public function resolveBreakWindow(string $day, array $constraints): ?array
    {
        $schedule = $constraints['breakSchedule'] ?? BreakSchedule::fromHardConstraints([]);
        $main = $schedule->mainFor($day);

        return $main ? ['start' => $this->toMinutes($main['start_time']), 'end' => $this->toMinutes($main['end_time'])] : null;
    }
    public function overlayJointCourses(array $slots, string $day, array $jointByDay): array
    {
        $dayCourses = $jointByDay[$day] ?? [];

        if (empty($dayCourses)) {
            return $slots;
        }

        foreach ($slots as $slot) {
            if ($slot->isBreak()) {
                continue;
            }

            $slotStart = $this->toMinutes($slot->start_time);
            $slotEnd = $this->toMinutes($slot->end_time);
            $jc = collect($dayCourses)->first(
                fn($course) => $slotStart >= $this->toMinutes($course['start_time']) && $slotEnd <= $this->toMinutes($course['end_time'])
            );

            if ($jc) {
                $slot->type       = GridSlotDTO::TYPE_JOINT;
                $slot->course_id  = $jc['course_id']  ?? null;
                $slot->teacher_id = $jc['teacher_id'] ?? null;
                $slot->hall_id    = $jc['hall_id']    ?? null;
            }
        }

        return $slots;
    }

    // ─── Slot factory ─────────────────────────────────────────────────────

    public function makeSlot(string $day, int $startMinutes, int $endMinutes, string $type): GridSlotDTO
    {
        return new GridSlotDTO(
            day: $day,
            start_time: $this->toTime($startMinutes),
            end_time: $this->toTime($endMinutes),
            type: $type,
            teacher_id: null,
            course_id: null,
            hall_id: null,
        );
    }
    public function toMinutes(string $time): int
    {
        [$h, $m] = explode(':', $time);
        return (int) $h * 60 + (int) $m;
    }
    public function toTime(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }
    public function overlapsBreak(int $slotStart, int $slotEnd, array $breakWindow): bool
    {
        return $slotStart < $breakWindow['end'] && $slotEnd > $breakWindow['start'];
    }
    public function dayHasNoBreak(string $day, bool|array $noBp): bool
    {
        if (is_bool($noBp)) {
            return $noBp;
        }

        return in_array($day, array_map('strtolower', $noBp), strict: true);
    }
    public function indexByDay(array $items, ?string $valueKey = null, bool $groupMultiple = false): array
    {
        $index = [];

        foreach ($items as $item) {
            $day   = strtolower($item['day']);
            $value = $valueKey !== null ? $item[$valueKey] : $item;

            if ($groupMultiple) {
                $index[$day][] = $value;
            } else {
                $index[$day] = $value;
            }
        }

        return $index;
    }
}
