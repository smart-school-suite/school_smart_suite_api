<?php

namespace App\Schedular\SemesterTimetable\Builders\BlockerBuilder\Blockers\Teacher;

use App\Schedular\SemesterTimetable\Helpers\GenerateId;
use App\Constant\Violation\SemesterTimetable\Teacher\TeacherDailyHours;
use App\Schedular\SemesterTimetable\Builders\BlockerBuilder\Contracts\BlockerBuilder;
use App\Schedular\SemesterTimetable\DTO\BlockerDTO;

class TeacherDailyHourBlocker implements BlockerBuilder
{
    public static function type(): string
    {
        return TeacherDailyHours::KEY;
    }

    public function build(array $blocker): BlockerDTO
    {
        $violation = new BlockerDTO();
        $violation->type = TeacherDailyHours::KEY;
        $violation->entity = array_filter([
            "type" => TeacherDailyHours::KEY,
            "teacher_id" => $blocker["teacher_id"] ?? null,
            "day" => $blocker["day"] ?? null,
            "max" => $blocker["max"] ?? null,
            "min" => $blocker["min"] ?? null,
        ], fn($value) => $value !== null);
        $violation->conflict = [
            "breach" => $blocker["breach"] ?? null,
            "min" => $blocker["min"] ?? null,
            "max" => $blocker["max"] ?? null,
            "total_hours" => $blocker["total_hours"] ?? null,
            // Hours taught that day in other timetables and joint courses, and in this one.
            "busy_hours" => $blocker["busy_hours"] ?? null,
            "lesson_hours" => $blocker["lesson_hours"] ?? null,
            // fixed_lessons or busy_elsewhere
            "reason" => $blocker["reason"] ?? null,
        ];
        $violation->evidence = array_filter([
            "type" => $blocker["conflict"]["slot_type"] ?? null,
            "start_time" => $blocker["conflict"]["start_time"] ?? null,
            "end_time" => $blocker["conflict"]["end_time"] ?? null,
            "day" => $blocker["conflict"]["day"] ?? null,
            "course_id" => $blocker["conflict"]["course_id"] ?? null,
            "teacher_id" => $blocker["conflict"]["teacher_id"] ?? null,
            "hall_id" => $blocker["conflict"]["hall_id"] ?? null
        ]);
        $violation->id = app(GenerateId::class)->generateId($violation->entity);

        return $violation;
    }
}
