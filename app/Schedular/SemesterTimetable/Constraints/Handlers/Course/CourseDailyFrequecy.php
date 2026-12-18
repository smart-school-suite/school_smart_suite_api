<?php

namespace App\Schedular\SemesterTimetable\Constraints\Handlers\Course;

use App\Constant\Constraint\SemesterTimetable\Course\CourseDailyFrequency;
use App\Constant\Violation\SemesterTimetable\Course\CourseDailyFrequency as CourseDailyFrequencyViolation;
use App\Schedular\SemesterTimetable\Constraints\Contracts\ConstraintHandler;
use App\Schedular\SemesterTimetable\Constraints\Core\ConstraintContext;
use App\Schedular\SemesterTimetable\Core\State;
use App\Schedular\SemesterTimetable\DTO\GridSlotDTO;

/**
 * Soft constraint: the most periods a course may have in one day
 * (course_daily_frequency {max_frequency, course_exceptions[{course_id, max_frequency}]}).
 *
 * Each period holding the course counts, regular or joint, so a double
 * lesson is two.
 *
 * Placement already skips a course once it has its most periods for the
 * day. Requested lessons are placed after it, so this handler runs once
 * they are in:
 *
 *  - Over the maximum: the course's latest placement periods of that day are
 *    made free periods until the day is back within it. Joint courses and
 *    requested lessons are never removed.
 *  - Still over (fixed lessons alone exceed it): the day is left as it is
 *    and reported.
 *
 * Being soft, a breach never stops generation; the version is "partial".
 */
class CourseDailyFrequecy implements ConstraintHandler
{
    public static function supports(): string
    {
        return CourseDailyFrequency::KEY;
    }

    public function handle(array $requestPayload, State $state): void
    {
        $context = ConstraintContext::fromPayload($requestPayload);

        if ($context->cDailyFrequency() === null) {
            return;
        }

        foreach ($context->opDays() as $day) {
            $day = strtolower($day);
            $fixed = null;

            foreach ($this->periodsByCourse($state, $day) as $courseId => $periods) {
                $max = $context->cDailyMaxFor($courseId);

                if ($max === null || count($periods) <= $max) {
                    continue;
                }

                $fixed ??= $this->fixedTimes($context, $day);
                $this->trim($periods, count($periods) - $max, $fixed);
                $total = count(array_filter($periods, fn(GridSlotDTO $slot) => $slot->course_id === $courseId));

                if ($total > $max) {
                    $this->report($state, $courseId, $day, $max, $total);
                }
            }
        }
    }

    /** @return array<string, GridSlotDTO[]> the day's periods of each course, earliest first */
    private function periodsByCourse(State $state, string $day): array
    {
        $periods = array_values(array_filter(
            $state->grid,
            fn($slot) => $slot instanceof GridSlotDTO
                && strtolower($slot->day) === $day
                && ($slot->isRegular() || $slot->isJoint())
                && !empty($slot->course_id)
        ));

        usort($periods, fn(GridSlotDTO $a, GridSlotDTO $b) => strcmp($a->start_time, $b->start_time));

        $byCourse = [];
        foreach ($periods as $slot) {
            $byCourse[$slot->course_id][] = $slot;
        }

        return $byCourse;
    }

    /** Frees the course's latest placement periods of the day, never joint or requested ones. */
    private function trim(array $periods, int $excess, array $fixed): void
    {
        $removable = array_filter(
            array_reverse($periods),
            fn(GridSlotDTO $slot) => !$slot->isJoint() && !isset($fixed["{$slot->start_time}-{$slot->end_time}"])
        );

        foreach (array_slice($removable, 0, $excess) as $slot) {
            $slot->type = GridSlotDTO::TYPE_FREE;
            $slot->course_id = null;
            $slot->teacher_id = null;
            $slot->hall_id = null;
        }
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

    private function report(State $state, string $courseId, string $day, int $max, int $total): void
    {
        $state->violations['soft'][] = [
            'constraint_failed' => [
                'key' => self::supports(),
                'course_id' => $courseId,
                'day' => $day,
                'breach' => 'max',
                'max' => $max,
                'course_frequency' => $total,
            ],
            'blockers' => [[
                'key' => CourseDailyFrequencyViolation::KEY,
                'course_id' => $courseId,
                'day' => $day,
                'breach' => 'max',
                'max' => $max,
                'min' => null,
                'course_frequency' => $total,
                'reason' => 'fixed_lessons',
                'conflict' => ['day' => $day, 'course_id' => $courseId, 'slot_type' => self::supports()],
            ]],
        ];
    }
}
