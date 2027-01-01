<?php

namespace App\Services\AcademicYear;

use App\Models\AcademicYear\SystemAcademicYear;
use Illuminate\Support\Collection;

class SystemAcademicYearService
{
    public function getAllSystemAcademicYears(): Collection
    {
        return SystemAcademicYear::query()
            ->orderBy('year_start', 'desc')
            ->get();
    }
    public function getSystemAcademicYearByCurrentYear(): Collection
    {
        $academicStartYear = SystemAcademicYear::currentStartYear();

        return SystemAcademicYear::query()
            ->whereIn('year_start', [
                $academicStartYear,
                $academicStartYear + 1,
            ])
            ->orderBy('year_start')
            ->get()
            ->map(function (SystemAcademicYear $year) use ($academicStartYear) {
                return [
                    'id'         => $year->id,
                    'name'       => $year->name,
                    'year_start' => $year->year_start,
                    'year_end'   => $year->year_end,
                    'label'      => (int) $year->year_start === $academicStartYear
                        ? 'current'
                        : 'future',
                    'created_at' => $year->created_at,
                    'updated_at' => $year->updated_at,
                ];
            });
    }
}
