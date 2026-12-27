<?php

namespace Tests\Feature\AcademicYear;

use App\Services\AcademicYear\SchoolAcademicYearService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SchoolAcademicYearDetailsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-18 10:00:00');

        DB::table('system_academic_years')->insert(['id' => 'sys-26', 'name' => '2026/2027', 'year_start' => 2026, 'year_end' => 2027]);
        DB::table('levels')->insert(['id' => 'lvl-1', 'name' => 'Level 100', 'level' => 100, 'program_name' => 'l1', 'level_type_id' => 't']);
        DB::table('departments')->insert(['id' => 'dept-1', 'department_name' => 'Computing', 'school_branch_id' => 'branch-1']);
        DB::table('specialties')->insert(['id' => 'swe-1', 'specialty_name' => 'Software Engineering', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'dept-1', 'level_id' => 'lvl-1']);
        DB::table('school_academic_years')->insert(['id' => 'year-1', 'specialty_id' => 'swe-1', 'school_branch_id' => 'branch-1', 'system_academic_year_id' => 'sys-26', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31']);
        DB::table('semesters')->insert([
            ['id' => 'sem-1', 'name' => 'First Semester', 'count' => 1, 'program_name' => 'first'],
            ['id' => 'sem-2', 'name' => 'Second Semester', 'count' => 2, 'program_name' => 'second'],
        ]);
        DB::table('school_semesters')->insert([
            ['id' => 'ss-2', 'semester_id' => 'sem-2', 'school_year_id' => 'year-1', 'school_branch_id' => 'branch-1', 'start_date' => '2027-02-01', 'end_date' => '2027-06-30', 'timetable_published' => false],
            ['id' => 'ss-1', 'semester_id' => 'sem-1', 'school_year_id' => 'year-1', 'school_branch_id' => 'branch-1', 'start_date' => '2026-09-01', 'end_date' => '2027-01-31', 'timetable_published' => true],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function details(): array
    {
        return app(SchoolAcademicYearService::class)->getSchoolAcademicYearById((object) ['id' => 'branch-1'], 'year-1');
    }

    public function test_details_describe_the_year_its_progress_and_its_semesters(): void
    {
        $details = $this->details();

        $this->assertSame('ongoing', $details['status']);
        $this->assertSame('2026/2027', $details['system_academic_year']['name']);
        $this->assertSame('Computing', $details['specialty']['department']['department_name']);
        $this->assertSame('Level 100', $details['specialty']['level']['name']);
        $this->assertSame(334, $details['duration_days']);
        $this->assertSame(79, $details['elapsed_days']);
        $this->assertNotEmpty($details['locks']['start_date'], 'A start date that has passed cannot change.');
        $this->assertSame(['First Semester', 'Second Semester'], $details['semesters']->pluck('name')->all());
        $this->assertSame(['ongoing', 'upcoming'], $details['semesters']->pluck('status')->all());
        $this->assertTrue($details['semesters'][0]['timetable_published']);
        $this->assertSame(['students' => 0, 'activated_students' => 0, 'semesters' => 2, 'exams' => 0, 'resit_exams' => 0, 'fee_schedules' => 0], $details['counts']);
        $this->assertArrayNotHasKey('school_semester', $details);
        $this->assertArrayNotHasKey('exam_count', $details);
    }

    public function test_counted_records_point_at_the_year_through_existing_columns(): void
    {
        foreach ([
            'students' => 'school_academic_year_id',
            'activation_code_usages' => 'school_academic_year_id',
            'school_semesters' => 'school_year_id',
            'exams' => 'school_year_id',
            'resit_exams' => 'school_year_id',
            'fee_schedules' => 'school_year_id',
        ] as $table => $column) {
            $this->assertTrue(Schema::hasColumn($table, $column), "{$table}.{$column} does not exist");
        }
    }
}
