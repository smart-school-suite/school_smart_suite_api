<?php

namespace App\Schedular\SemesterTimetable\Builders\DiagnosticBuilder\Diagnostics\Teacher;

use App\Constant\Constraint\SemesterTimetable\Teacher\TeacherDailyHours;
use App\Schedular\SemesterTimetable\Builders\BlockerBuilder\Core\BlockerRegistry;
use App\Schedular\SemesterTimetable\Builders\DiagnosticBuilder\Contracts\DiagnosticBuilder;
use App\Schedular\SemesterTimetable\DTO\DiagnosticDTO;
use App\Schedular\SemesterTimetable\Helpers\GenerateId;

/** A teacher whose day is over their maximum teaching hours (soft). */
class TeacherDailyHour implements DiagnosticBuilder
{
    public static function type(): string
    {
        return TeacherDailyHours::KEY;
    }

    public function build(array $diagnostic): DiagnosticDTO
    {
        $diagnosticDTO = new DiagnosticDTO();
        $constraintFailed = $diagnostic["constraint_failed"];
        $details = array_filter([
            "teacher_id" => $constraintFailed["teacher_id"] ?? null,
            "day" => $constraintFailed["day"] ?? null,
            "breach" => $constraintFailed["breach"] ?? null,
            "min" => $constraintFailed["min"] ?? null,
            "max" => $constraintFailed["max"] ?? null,
            "total_hours" => $constraintFailed["total_hours"] ?? null,
        ], fn($value) => $value !== null);

        $diagnosticDTO->constraint_failed = [
            "type" => TeacherDailyHours::KEY,
            "id" => app(GenerateId::class)->generateId([
                "type" => TeacherDailyHours::KEY,
                "teacher_id" => $details["teacher_id"] ?? null,
                "day" => $details["day"] ?? null,
            ]),
            "details" => $details,
        ];
        $diagnosticDTO->blockers = app(BlockerRegistry::class)->build($diagnostic["blockers"] ?? [])->toArray();

        return $diagnosticDTO;
    }
}
