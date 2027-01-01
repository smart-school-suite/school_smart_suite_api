<?php

namespace Tests\Feature\AcademicYear;

use App\Models\AcademicYear\SystemAcademicYear;
use Database\Seeders\SystemAcademicYearSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SystemAcademicYearSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_earlier_academic_years_are_kept_when_the_calendar_year_changes(): void
    {
        $this->travelTo('2026-12-31 12:00:00');
        $this->seed(SystemAcademicYearSeeder::class);
        $current = SystemAcademicYear::where('year_start', 2026)->sole();

        $this->travelTo('2027-01-01 12:00:00');
        $this->seed(SystemAcademicYearSeeder::class);
        $this->seed(SystemAcademicYearSeeder::class);

        $this->assertNotNull($current->fresh(), '2026-2027 is still the current academic year in January 2027.');
        $this->assertSame(
            [2026, 2027, 2028],
            SystemAcademicYear::orderBy('year_start')->pluck('year_start')->map(fn ($year) => (int) $year)->all()
        );
    }
}
