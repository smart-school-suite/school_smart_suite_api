<?php

namespace App\Schedular\SemesterTimetable\Builders\DiagnosticBuilder\Diagnostics\Schedule;

use App\Schedular\SemesterTimetable\Helpers\GenerateId;
use App\Constant\Constraint\SemesterTimetable\Schedule\ScheduleDailyPeriod;
use App\Schedular\SemesterTimetable\Builders\BlockerBuilder\Core\BlockerRegistry;
use App\Schedular\SemesterTimetable\Builders\DiagnosticBuilder\Contracts\DiagnosticBuilder;
use App\Schedular\SemesterTimetable\DTO\DiagnosticDTO;

class DailyPeriodDiagnostic implements DiagnosticBuilder
{
    public static function type(): string
    {
        return ScheduleDailyPeriod::KEY;
    }

    public function build(array $diagnostic): DiagnosticDTO
    {
        $diagnosticDTO = new DiagnosticDTO();
        $constraintFailed = $diagnostic["constraint_failed"];
        $blockerEngine = app(BlockerRegistry::class);
        $details = array_filter([
            "day" => $constraintFailed["day"] ?? null,
            "breach" => $constraintFailed["breach"] ?? null,
            "min" => $constraintFailed["min"] ?? null,
            "max" => $constraintFailed["max"] ?? null,
            "total_periods" => $constraintFailed["total_periods"] ?? null,
        ], fn($value) => $value !== null);

        $diagnosticDTO->constraint_failed = [
            "type" => ScheduleDailyPeriod::KEY,
            "id" => app(GenerateId::class)->generateId([
                "type" => ScheduleDailyPeriod::KEY,
                "day" => $details["day"] ?? null,
                "breach" => $details["breach"] ?? null,
            ]),
            "details" => $details,
        ];
        $diagnosticDTO->blockers = $blockerEngine->build($diagnostic["blockers"] ?? [])->toArray();
        return $diagnosticDTO;
    }
}
