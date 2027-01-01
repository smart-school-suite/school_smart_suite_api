<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\AcademicYear\SystemAcademicYear;

class SystemAcademicYearSeeder extends Seeder
{
    public function run(): void
    {
        $currentYear = now()->year;

        $ranges = [
            [$currentYear, $currentYear + 1],
            [$currentYear + 1, $currentYear + 2],
        ];

        // Only adds years, never deletes: past years are still referenced, and deleting one
        // would cascade to every school's academic years. From January to July the current
        // academic year is also the one that started last year.
        foreach ($ranges as [$start, $end]) {
            SystemAcademicYear::firstOrCreate(
                [
                    'year_start' => $start,
                    'year_end'   => $end,
                ],
                [
                    'name' => "{$start}-{$end}",
                ]
            );
        }
    }
}
