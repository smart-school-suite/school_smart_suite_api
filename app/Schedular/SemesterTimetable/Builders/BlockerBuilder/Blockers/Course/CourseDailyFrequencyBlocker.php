<?php

namespace App\Schedular\SemesterTimetable\Builders\BlockerBuilder\Blockers\Course;

use App\Schedular\SemesterTimetable\Helpers\GenerateId;
use App\Constant\Violation\SemesterTimetable\Course\CourseDailyFrequency;
use App\Schedular\SemesterTimetable\Builders\BlockerBuilder\Contracts\BlockerBuilder;
use App\Schedular\SemesterTimetable\DTO\BlockerDTO;
class CourseDailyFrequencyBlocker implements BlockerBuilder
{
    public static function type(): string
    {
        return CourseDailyFrequency::KEY;
    }

    public function build(array $blocker): BlockerDTO
    {
        $violation = new BlockerDTO();
        $violation->type = CourseDailyFrequency::KEY;
        $violation->entity = array_filter([
            "type" => CourseDailyFrequency::KEY,
            "course_id" => $blocker["course_id"] ?? null,
            "day" => $blocker["day"] ?? null,
            "max" => $blocker["max"] ?? null,
            "min" => $blocker["min"] ?? null,
        ], fn($value) => $value !== null);
        $violation->conflict = [
            "breach" => $blocker["breach"] ?? null,
            "min" => $blocker["min"] ?? null,
            "max" => $blocker["max"] ?? null,
            "course_frequency" => $blocker["course_frequency"] ?? null,
            // fixed_lessons: requested lessons and joint courses alone exceed it.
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
