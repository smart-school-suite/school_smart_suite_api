<?php

namespace App\Schedular\SemesterTimetable\Builders\DiagnosticBuilder\Diagnostics\Course;

use App\Constant\Constraint\SemesterTimetable\Course\CourseDailyFrequency;
use App\Schedular\SemesterTimetable\Builders\BlockerBuilder\Core\BlockerRegistry;
use App\Schedular\SemesterTimetable\Builders\DiagnosticBuilder\Contracts\DiagnosticBuilder;
use App\Schedular\SemesterTimetable\DTO\DiagnosticDTO;
use App\Schedular\SemesterTimetable\Helpers\GenerateId;

/** A course with more periods in a day than its maximum (soft). */
class CourseDailyFrequencyDiagnostic implements DiagnosticBuilder
{
    public static function type(): string
    {
        return CourseDailyFrequency::KEY;
    }

    public function build(array $diagnostic): DiagnosticDTO
    {
        $diagnosticDTO = new DiagnosticDTO();
        $constraintFailed = $diagnostic["constraint_failed"];
        $details = array_filter([
            "course_id" => $constraintFailed["course_id"] ?? null,
            "day" => $constraintFailed["day"] ?? null,
            "breach" => $constraintFailed["breach"] ?? null,
            "min" => $constraintFailed["min"] ?? null,
            "max" => $constraintFailed["max"] ?? null,
            "course_frequency" => $constraintFailed["course_frequency"] ?? null,
        ], fn($value) => $value !== null);

        $diagnosticDTO->constraint_failed = [
            "type" => CourseDailyFrequency::KEY,
            "id" => app(GenerateId::class)->generateId([
                "type" => CourseDailyFrequency::KEY,
                "course_id" => $details["course_id"] ?? null,
                "day" => $details["day"] ?? null,
            ]),
            "details" => $details,
        ];
        $diagnosticDTO->blockers = app(BlockerRegistry::class)->build($diagnostic["blockers"] ?? [])->toArray();

        return $diagnosticDTO;
    }
}
