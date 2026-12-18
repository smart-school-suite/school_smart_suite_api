<?php

namespace App\Schedular\SemesterTimetable\Constraints\Handlers\Teacher;

use App\Constant\Constraint\SemesterTimetable\Teacher\TeacherWeeklyHours as TeacherWeeklyHoursConstraint;
use App\Constant\Violation\SemesterTimetable\Teacher\TeacherWeeklyHours as TeacherWeeklyHoursViolation;
use App\Schedular\SemesterTimetable\Constraints\Contracts\ConstraintHandler;
use App\Schedular\SemesterTimetable\Constraints\Core\ConstraintContext;
use App\Schedular\SemesterTimetable\Core\State;
use App\Schedular\SemesterTimetable\DTO\GridSlotDTO;
use App\Schedular\SemesterTimetable\Placement\Support\TimeHelper;

/**
 * Soft constraint: the most teaching hours a teacher may have in the week
 * (teacher_weekly_hours {max_hours, teacher_exceptions[{teacher_id, max_hours}]}).
 *
 * A teacher's week is every lesson of theirs in this timetable (regular and
 * joint) plus their busy periods elsewhere: lessons in the active timetables
 * of other semesters and joint course slots this class does not share.
 *
 * Placement already skips a teacher once a lesson would take them over the
 * maximum. Requested lessons are placed after it, so this handler runs once
 * they are in:
 *
 *  - Over the maximum: the latest lessons placement added for the teacher
 *    are made free periods until the week is back within it. Joint courses
 *    and requested lessons are never removed.
 *  - Still over (fixed lessons and teaching elsewhere alone exceed it): the
 *    week is left as it is and reported, with how much comes from elsewhere.
 *
 * Being soft, a breach never stops generation; the version is "partial".
 */
class TeacherWeeklyHours implements ConstraintHandler
{
    public static function supports(): string
    {
        return TeacherWeeklyHoursConstraint::KEY;
    }

    public function handle(array $requestPayload, State $state): void
    {
        $context = ConstraintContext::fromPayload($requestPayload);

        if ($context->tWeeklyHours() === null) {
            return;
        }

        $days = $context->opDays()->map(fn($day) => strtolower($day))->values()->all();
        $dayOrder = array_flip($days);

        foreach ($this->teacherIds($context, $state) as $teacherId) {
            $max = $context->tWeeklyMaxHoursFor($teacherId);

            if ($max === null) {
                continue;
            }

            $maxMinutes = (int) round($max * 60);
            $busyMinutes = $this->busyMinutes($context, $teacherId);
            $lessons = $this->lessons($state, $teacherId, $dayOrder);
            $total = $busyMinutes + $this->minutesOf($lessons);

            if ($total <= $maxMinutes) {
                continue;
            }

            $total -= $this->trim($context, $lessons, $total - $maxMinutes);

            if ($total > $maxMinutes) {
                $lessons = $this->lessons($state, $teacherId, $dayOrder);
                $this->report($state, $teacherId, $max, $total, $busyMinutes, $lessons, $days);
            }
        }
    }

    /** @return string[] teachers with a lesson in the grid or a busy period elsewhere */
    private function teacherIds(ConstraintContext $context, State $state): array
    {
        $ids = [];

        foreach ($state->grid as $slot) {
            if ($slot instanceof GridSlotDTO && !empty($slot->teacher_id) && !empty($slot->course_id)) {
                $ids[$slot->teacher_id] = true;
            }
        }

        foreach ($context->tBusySlots() as $busy) {
            if (!empty($busy['teacher_id'])) {
                $ids[$busy['teacher_id']] = true;
            }
        }

        return array_keys($ids);
    }

    private function busyMinutes(ConstraintContext $context, string $teacherId): int
    {
        return $context->tBusySlots()
            ->filter(fn($busy) => ($busy['teacher_id'] ?? null) === $teacherId)
            ->sum(fn($busy) => $this->minutes($busy['start_time'], $busy['end_time']));
    }

    /** @return GridSlotDTO[] the teacher's lessons in the week, earliest first */
    private function lessons(State $state, string $teacherId, array $dayOrder): array
    {
        $lessons = array_values(array_filter(
            $state->grid,
            fn($slot) => $slot instanceof GridSlotDTO
                && $slot->teacher_id === $teacherId
                && ($slot->isRegular() || $slot->isJoint())
                && !empty($slot->course_id)
        ));

        usort($lessons, fn(GridSlotDTO $a, GridSlotDTO $b) => [$dayOrder[strtolower($a->day)] ?? 99, $a->start_time]
            <=> [$dayOrder[strtolower($b->day)] ?? 99, $b->start_time]);

        return $lessons;
    }

    /** @param GridSlotDTO[] $lessons */
    private function minutesOf(array $lessons): int
    {
        return array_sum(array_map(fn(GridSlotDTO $slot) => $this->minutes($slot->start_time, $slot->end_time), $lessons));
    }

    /**
     * Frees the teacher's latest placement lessons until $excess minutes are
     * gone, never joint or requested ones. Returns the minutes freed.
     */
    private function trim(ConstraintContext $context, array $lessons, int $excess): int
    {
        $freed = 0;
        $fixed = [];

        foreach (array_reverse($lessons) as $slot) {
            if ($freed >= $excess) {
                break;
            }

            $day = strtolower($slot->day);
            $fixed[$day] ??= $this->fixedTimes($context, $day);

            if ($slot->isJoint() || isset($fixed[$day]["{$slot->start_time}-{$slot->end_time}"])) {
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

    /** @param GridSlotDTO[] $lessons the teacher's remaining lessons, earliest first */
    private function report(State $state, string $teacherId, float $max, int $totalMinutes, int $busyMinutes, array $lessons, array $days): void
    {
        $hours = fn(int $minutes) => round($minutes / 60, 2);
        $lessonMinutes = $totalMinutes - $busyMinutes;
        // The week is reported on its last teaching day, where the limit runs out.
        $day = $lessons ? strtolower(end($lessons)->day) : (end($days) ?: null);
        $reason = $busyMinutes > (int) round($max * 60) ? 'busy_elsewhere' : 'fixed_lessons';

        $state->violations['soft'][] = [
            'constraint_failed' => array_filter([
                'key' => self::supports(),
                'teacher_id' => $teacherId,
                'day' => $day,
                'max_hours' => $max,
                'total_hours' => $hours($totalMinutes),
            ], fn($value) => $value !== null),
            'blockers' => [array_filter([
                'key' => TeacherWeeklyHoursViolation::KEY,
                'teacher_id' => $teacherId,
                'day' => $day,
                'max' => $max,
                'total_hours' => $hours($totalMinutes),
                'busy_hours' => $hours($busyMinutes),
                'lesson_hours' => $hours($lessonMinutes),
                'reason' => $reason,
                'conflict' => ['day' => $day, 'teacher_id' => $teacherId, 'slot_type' => self::supports()],
            ], fn($value) => $value !== null)],
        ];
    }

    private function minutes(string $start, string $end): int
    {
        return max(0, TimeHelper::toMinutes($end) - TimeHelper::toMinutes($start));
    }
}
