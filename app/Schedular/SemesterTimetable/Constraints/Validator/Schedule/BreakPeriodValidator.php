<?php

namespace App\Schedular\SemesterTimetable\Constraints\Validator\Schedule;

use App\Constant\Violation\SemesterTimetable\Schedule\BreakPeriod;
use App\Schedular\SemesterTimetable\Constraints\Core\ConstraintContext;
use App\Schedular\SemesterTimetable\Constraints\Validator\Contracts\ValidatorInterface;
use Carbon\Carbon;

class BreakPeriodValidator implements ValidatorInterface
{
    public function check(ConstraintContext $context, array $params): ?array
    {
        $day   = strtolower($params['day']);
        $start = Carbon::parse($params['start_time']);
        $end   = Carbon::parse($params['end_time']);

        // Every break of the day: the main break and any additional ones.
        foreach ($context->breakWindows($day) as $breakWin) {
            if (!($start->lessThan($breakWin['end']) && $end->greaterThan($breakWin['start']))) {
                continue;
            }

            return [
                'key'        => BreakPeriod::KEY,
                'day'        => $day,
                'start_time' => $breakWin['start']->format('H:i'),
                'end_time'   => $breakWin['end']->format('H:i'),
                "conflict" => array_filter([
                    "course_id" => $params["course_id"] ?? null,
                    "hall_id" => $params["hall_id"] ?? null,
                    "slot_type" => $params["slot_type"] ?? null,
                    "teacher_id" => $params["teacher_id"] ?? null,
                    "day" => $params["day"] ?? null,
                    "start_time" => $params["start_time"] ?? null,
                    "end_time" => $params["end_time"] ?? null,
                ])
            ];
        }

        return [];
    }
}
