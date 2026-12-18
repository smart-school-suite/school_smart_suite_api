<?php

namespace App\Schedular\SemesterTimetable\Builders\BlockerBuilder\Blockers\Teacher;

use App\Constant\Violation\SemesterTimetable\Teacher\TeacherWeeklyHours;
use App\Schedular\SemesterTimetable\Builders\BlockerBuilder\Contracts\BlockerBuilder;
use App\Schedular\SemesterTimetable\DTO\BlockerDTO;
use App\Schedular\SemesterTimetable\Helpers\GenerateId;

class TeacherWeeklyHourBlocker implements BlockerBuilder
{
    public static function type(): string
    {
        return TeacherWeeklyHours::KEY;
    }

    public function build(array $blocker): BlockerDTO
    {
        $violation = new BlockerDTO();
        $violation->type = TeacherWeeklyHours::KEY;
        $violation->entity = array_filter([
            "type" => TeacherWeeklyHours::KEY,
            "teacher_id" => $blocker["teacher_id"] ?? null,
            "max" => $blocker["max"] ?? null,
        ], fn($value) => $value !== null);
        $violation->conflict = [
            "max" => $blocker["max"] ?? null,
            "total_hours" => $blocker["total_hours"] ?? null,
            // Hours taught in other timetables and joint courses, and in this one.
            "busy_hours" => $blocker["busy_hours"] ?? null,
            "lesson_hours" => $blocker["lesson_hours"] ?? null,
            // fixed_lessons or busy_elsewhere
            "reason" => $blocker["reason"] ?? null,
        ];
        $violation->evidence = array_filter([
            "type" => $blocker["conflict"]["slot_type"] ?? null,
            "day" => $blocker["conflict"]["day"] ?? null,
            "teacher_id" => $blocker["conflict"]["teacher_id"] ?? null,
        ]);
        $violation->id = app(GenerateId::class)->generateId($violation->entity);

        return $violation;
    }
}
