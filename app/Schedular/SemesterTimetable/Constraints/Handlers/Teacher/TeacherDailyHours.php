<?php

namespace App\Schedular\SemesterTimetable\Constraints\Handlers\Teacher;

use App\Constant\Constraint\SemesterTimetable\Teacher\TeacherDailyHours as TeacherDailyHoursConstraint;
use App\Constant\Violation\SemesterTimetable\Teacher\TeacherDailyHours as TeacherDailyHoursViolation;
use App\Schedular\SemesterTimetable\Constraints\Contracts\ConstraintHandler;
use App\Schedular\SemesterTimetable\Constraints\Core\ConstraintContext;
use App\Schedular\SemesterTimetable\Core\State;
use App\Schedular\SemesterTimetable\DTO\GridSlotDTO;
use App\Schedular\SemesterTimetable\Placement\Support\TimeHelper;

/**
 * Soft constraint: the most teaching hours a teacher may have in one day
 * (teacher_daily_hours {max_hours, teacher_exceptions[{teacher_id, max_hours}]}).
 *
 * A teacher's day is every lesson of theirs that day in this timetable
 * (regular and joint) plus their busy periods that day elsewhere: lessons in
 * the active timetables of other semesters and joint course slots this class
 * does not share.
 *
 * Placement already skips a teacher once a lesson would take their day over
 * the maximum. Requested lessons are placed after it, so this handler runs
 * once they are in:
 *
 *  - Over the maximum: the teacher's latest placement lessons of that day
 *    are made free periods until the day is back within it. Joint courses
 *    and requested lessons are never removed.
 *  - Still over (fixed lessons and teaching elsewhere alone exceed it): the
 *    day is left as it is and reported, with how much comes from elsewhere.
 *
 * Being soft, a breach never stops generation; the version is "partial".
 */
class TeacherDailyHours implements ConstraintHandler
{
    public static function supports(): string
    {
        return TeacherDailyHoursConstraint::KEY;
    }

    public function handle(array $requestPayload, State $state): void
    {
        $context = ConstraintContext::fromPayload($requestPayload);

        if ($context->tDailyHours() === null) {
            return;
        }

        foreach ($context->opDays() as $day) {
            $day = strtolower($day);
            $fixed = null;

            foreach ($this->teacherIds($context, $state, $day) as $teacherId) {
                $max = $context->tDailyMaxHoursFor($teacherId);

                if ($max === null) {
                    continue;
                }

                $maxMinutes = (int) round($max * 60);
                $busyMinutes = $context->tBusySlotsFor($teacherId, $day)
                    ->sum(fn($busy) => $this->minutes($busy['start_time'], $busy['end_time']));
                $lessons = $this->lessons($state, $teacherId, $day);
                $total = $busyMinutes + array_sum(array_map(
                    fn(GridSlotDTO $slot) => $this->minutes($slot->start_time, $slot->end_time),
                    $lessons
                ));

                if ($total <= $maxMinutes) {
                    continue;
                }

                $fixed ??= $this->fixedTimes($context, $day);
                $total -= $this->trim($lessons, $total - $maxMinutes, $fixed);

                if ($total > $maxMinutes) {
                    $this->report($state, $teacherId, $day, $max, $total, $busyMinutes);
                }
            }
        }
    }

    /** @return string[] teachers with a lesson or a busy period on the day */
    private function teacherIds(ConstraintContext $context, State $state, string $day): array
    {
        $ids = [];

        foreach ($state->grid as $slot) {
            if ($slot instanceof GridSlotDTO && strtolower($slot->day) === $day && !empty($slot->teacher_id) && !empty($slot->course_id)) {
                $ids[$slot->teacher_id] = true;
            }
        }

        foreach ($context->tBusySlotsForDay($day) as $busy) {
            if (!empty($busy['teacher_id'])) {
                $ids[$busy['teacher_id']] = true;
            }
        }

        return array_keys($ids);
    }

    /** @return GridSlotDTO[] the teacher's lessons of the day, earliest first */
    private function lessons(State $state, string $teacherId, string $day): array
    {
        $lessons = array_values(array_filter(
            $state->grid,
            fn($slot) => $slot instanceof GridSlotDTO
                && strtolower($slot->day) === $day
                && $slot->teacher_id === $teacherId
                && ($slot->isRegular() || $slot->isJoint())
                && !empty($slot->course_id)
        ));

        usort($lessons, fn(GridSlotDTO $a, GridSlotDTO $b) => strcmp($a->start_time, $b->start_time));

        return $lessons;
    }

    /**
     * Frees the teacher's latest placement lessons of the day until $excess
     * minutes are gone, never joint or requested ones. Returns the minutes freed.
     */
    private function trim(array $lessons, int $excess, array $fixed): int
    {
        $freed = 0;

        foreach (array_reverse($lessons) as $slot) {
            if ($freed >= $excess) {
                break;
            }

            if ($slot->isJoint() || isset($fixed["{$slot->start_time}-{$slot->end_time}"])) {
                continue;
            }

            $freed += $this->minutes($slot->start_time, $slot->end_time);
            $slot->type = GridSlotDTO::TYPE_FREE;
            $slot->course_id = null;
            $slot->teacher_id = null;
            $slot->hall_id = null;
        }

        return $freed;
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

    private function report(State $state, string $teacherId, string $day, float $max, int $totalMinutes, int $busyMinutes): void
    {
        $hours = fn(int $minutes) => round($minutes / 60, 2);
        $reason = $busyMinutes > (int) round($max * 60) ? 'busy_elsewhere' : 'fixed_lessons';

        $state->violations['soft'][] = [
            'constraint_failed' => [
                'key' => self::supports(),
                'teacher_id' => $teacherId,
                'day' => $day,
                'breach' => 'max',
                'max' => $max,
                'total_hours' => $hours($totalMinutes),
            ],
            'blockers' => [[
                'key' => TeacherDailyHoursViolation::KEY,
                'teacher_id' => $teacherId,
                'day' => $day,
                'breach' => 'max',
                'max' => $max,
                'min' => null,
                'total_hours' => $hours($totalMinutes),
                'busy_hours' => $hours($busyMinutes),
                'lesson_hours' => $hours($totalMinutes - $busyMinutes),
                'reason' => $reason,
                'conflict' => ['day' => $day, 'teacher_id' => $teacherId, 'slot_type' => self::supports()],
            ]],
        ];
    }

    private function minutes(string $start, string $end): int
    {
        return max(0, TimeHelper::toMinutes($end) - TimeHelper::toMinutes($start));
    }
}
