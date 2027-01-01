<?php

namespace Tests\Feature\AcademicYear;

use App\Jobs\SystemAcademicYear\CreateSystemAcademicYearJob;
use App\Models\AcademicYear\SystemAcademicYear;
use Carbon\Carbon;
use Database\Seeders\SystemAcademicYearSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The seeder runs on every deploy. It used to work from the calendar year
 * and delete every other year, so on 1 January it removed the academic year
 * still running (2026-2027 on 1 January 2027), which either failed on its
 * foreign keys or cascaded into the schools' academic years.
 */
class SystemAcademicYearSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('system_academic_years')->insert([
            ['id' => 'y2025', 'name' => '2025-2026', 'year_start' => 2025, 'year_end' => 2026],
            ['id' => 'y2026', 'name' => '2026-2027', 'year_start' => 2026, 'year_end' => 2027],
        ]);
        DB::table('school_academic_years')->insert([
            'id' => 'school-2026', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31',
            'specialty_id' => 'spec-1', 'system_academic_year_id' => 'y2026', 'school_branch_id' => 'branch-1',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function starts(): array
    {
        return SystemAcademicYear::orderBy('year_start')->pluck('year_start')->map(fn ($y) => (int) $y)->all();
    }

    public function test_entering_a_new_year_creates_the_new_academic_year_and_deletes_nothing(): void
    {
        Carbon::setTestNow('2026-12-31 23:00:00');
        $this->seed(SystemAcademicYearSeeder::class);
        $this->assertSame([2025, 2026, 2027], $this->starts());

        Carbon::setTestNow('2027-01-01 00:05:00');
        $this->seed(SystemAcademicYearSeeder::class);

        // 2028-2029 is new; 2026-2027 runs until July and stays, with the school year on it.
        $this->assertSame([2025, 2026, 2027, 2028], $this->starts());
        $this->assertDatabaseHas('system_academic_years', ['year_start' => 2028, 'year_end' => 2029, 'name' => '2028-2029']);
        $this->assertDatabaseHas('school_academic_years', ['id' => 'school-2026', 'system_academic_year_id' => 'y2026']);
    }

    public function test_running_it_again_adds_nothing(): void
    {
        Carbon::setTestNow('2027-03-15');

        $this->seed(SystemAcademicYearSeeder::class);
        $this->seed(SystemAcademicYearSeeder::class);

        $this->assertSame([2025, 2026, 2027, 2028], $this->starts());
    }

    public function test_the_running_academic_year_is_created_if_missing(): void
    {
        DB::table('system_academic_years')->where('id', 'y2026')->update(['year_start' => 2020, 'year_end' => 2021, 'name' => '2020-2021']);
        Carbon::setTestNow('2027-01-01');

        $this->seed(SystemAcademicYearSeeder::class);

        $this->assertSame([2020, 2025, 2026, 2027, 2028], $this->starts());
    }

    public function test_august_starts_the_next_academic_year(): void
    {
        Carbon::setTestNow('2027-07-31 23:00:00');
        $this->assertSame(2026, SystemAcademicYear::currentStartYear());

        Carbon::setTestNow('2027-08-01 00:00:00');
        $this->assertSame(2027, SystemAcademicYear::currentStartYear());
    }

    public function test_monthly_job_follows_the_same_rule(): void
    {
        Carbon::setTestNow('2027-01-01 00:00:00');

        (new CreateSystemAcademicYearJob())->handle();

        $this->assertSame([2025, 2026, 2027, 2028], $this->starts());
    }
}
