<?php

namespace App\Schedular\SemesterTimetable\Constraints\Handlers\Schedule;

use App\Constant\Constraint\SemesterTimetable\Schedule\ScheduleDailyPeriod as ScheduleDailyPeriodConstraint;
use App\Constant\Violation\SemesterTimetable\Schedule\ScheduleDailyPeriod as ScheduleDailyPeriodViolation;
use App\Schedular\SemesterTimetable\Constraints\Contracts\ConstraintHandler;
use App\Schedular\SemesterTimetable\Constraints\Core\ConstraintContext;
use App\Schedular\SemesterTimetable\Core\State;
use App\Schedular\SemesterTimetable\DTO\GridSlotDTO;

/**
 * Soft constraint: the fewest and most classes the class may have on a day
 * (schedule_periods_per_day {min_periods, max_periods, day_exceptions}).
 *
 * A class is a slot of the day holding a course (regular or joint). It runs
 * after placement and the request handlers, on the finished day:
 *
 *  - Over the maximum: the latest lessons placement added are made free
 *    periods until the day is at the maximum, so mornings stay full. Joint
 *    courses and requested lessons (requested slots, assignments, teacher
 *    and hall requested windows) are never removed; if they alone exceed the
 *    maximum the day stays over it and that is reported.
 *  - Under the minimum: placement already fills every period it can, so a
 *    short day is reported with the reason: the day has too few periods, or
 *    no teacher or hall was free for the rest.
 *
 * Being soft, a breach never stops generation; the version is "partial".
 */
class ScheduleDailyPeriod implements ConstraintHandler
{
    public static function supports(): string
    {
        return ScheduleDailyPeriodConstraint::KEY;
    }

    public function handle(array $requestPayload, State $state): void
    {
        $context = ConstraintContext::fromPayload($requestPayload);

        if ($context->dailyPeriods() === null) {
            return;
        }

        foreach ($context->opDays() as $day) {
            $day = strtolower($day);
            $limits = $context->dailyPeriodsFor($day);
            $min = isset($limits['min_periods']) ? (int) $limits['min_periods'] : null;
            $max = isset($limits['max_periods']) ? (int) $limits['max_periods'] : null;

            if ($min === null && $max === null) {
                continue;
            }

            $fixed = $this->fixedTimes($context, $day);
            $lessons = $this->lessons($state, $day);

            if ($max !== null && count($lessons) > $max) {
                $this->trim($lessons, count($lessons) - $max, $fixed);
                $lessons = $this->lessons($state, $day);
            }

            $total = count($lessons);

            if ($max !== null && $total > $max) {
                $this->report($state, $day, 'over', $min, $max, $total, [
                    'reason' => 'fixed_lessons',
                    'fixed_lessons' => $total,
                ]);
            }

            if ($min !== null && $total < $min) {
                $periods = $this->teachingPeriods($state, $day);
                $this->report($state, $day, 'under', $min, $max, $total, [
                    // Fewer periods than the minimum, or periods left empty because nobody was free.
                    'reason' => $periods < $min ? 'not_enough_periods' : 'no_free_teacher_or_hall',
                    'available_periods' => $periods,
                ]);
            }
        }
    }

    /** @return GridSlotDTO[] slots of the day holding a course, earliest first */
    private function lessons(State $state, string $day): array
    {
        $lessons = array_values(array_filter(
            $state->grid,
            fn($slot) => $slot instanceof GridSlotDTO
                && strtolower($slot->day) === $day
                && ($slot->isRegular() || $slot->isJoint())
                && !empty($slot->course_id)
        ));

        usort($lessons, fn(GridSlotDTO $a, GridSlotDTO $b) => strcmp($a->start_time, $b->start_time));

        return $lessons;
    }

    /** Periods of the day a class could be taught in (regular or joint, filled or not). */
    private function teachingPeriods(State $state, string $day): int
    {
        return count(array_filter(
            $state->grid,
            fn($slot) => $slot instanceof GridSlotDTO
                && strtolower($slot->day) === $day
                && ($slot->isRegular() || $slot->isJoint())
        ));
    }

    /**
     * Times of the day the school fixed: requested slots, assignments and
     * teacher or hall requested windows. Lessons there are never removed.
     *
     * @return array<string, true> "HH:MM-HH:MM" => true
     */
    private function fixedTimes(ConstraintContext $context, string $day): array
    {
        $times = [];

        foreach ([
            $context->cRequestedWindowsFor($day),
            $context->requestedAssignmentsFor($day),
            $context->tRequestedWindowsFor($day),
            $context->hRequestedWindowsFor($day),
        ] as $requests) {
            foreach ($requests as $request) {
                if (!empty($request['start_time']) && !empty($request['end_time'])) {
                    $times["{$request['start_time']}-{$request['end_time']}"] = true;
                }
            }
        }

        return $times;
    }

    /** Frees the latest placement lessons of the day, never joint or requested ones. */
    private function trim(array $lessons, int $excess, array $fixed): void
    {
        $removable = array_reverse(array_filter(
            $lessons,
            fn(GridSlotDTO $slot) => !$slot->isJoint() && !isset($fixed["{$slot->start_time}-{$slot->end_time}"])
        ));

        foreach (array_slice($removable, 0, $excess) as $slot) {
            $slot->type = GridSlotDTO::TYPE_FREE;
            $slot->course_id = null;
            $slot->teacher_id = null;
            $slot->hall_id = null;
        }
    }

    private function report(State $state, string $day, string $breach, ?int $min, ?int $max, int $total, array $details): void
    {
        $state->violations['soft'][] = [
            'constraint_failed' => array_filter([
                'key' => self::supports(),
                'day' => $day,
                'breach' => $breach,
                'min' => $min,
                'max' => $max,
                'total_periods' => $total,
            ], fn($value) => $value !== null),
            'blockers' => [array_filter([
                'key' => ScheduleDailyPeriodViolation::KEY,
                'day' => $day,
                'breach' => $breach,
                'min' => $min,
                'max' => $max,
                'total_period' => $total,
                ...$details,
                'conflict' => ['day' => $day, 'slot_type' => self::supports()],
            ], fn($value) => $value !== null)],
        ];
    }
}
