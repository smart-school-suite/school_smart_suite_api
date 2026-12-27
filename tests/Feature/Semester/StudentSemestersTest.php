<?php

namespace Tests\Feature\Semester;

use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** GET school-semester/student/semesters: the semesters a student follows. */
class StudentSemestersTest extends TestCase
{
    use \Tests\Concerns\ActivatesStudents;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('school_branches')->insert(['id' => 'branch-1', 'name' => 'Main', 'abbreviation' => 'M', 'school_id' => 'school-1']);
        DB::table('semesters')->insert([
            ['id' => 'sem-1', 'name' => 'first semester', 'count' => 1, 'program_name' => 'FIS'],
            ['id' => 'sem-2', 'name' => 'second semester', 'count' => 2, 'program_name' => 'SES'],
        ]);
        DB::table('level_types')->insert(['id' => 'type-100', 'name' => '100-Level Start', 'program_name' => 'level_start_100', 'description' => '-']);
        DB::table('levels')->insert(['id' => 'lvl-2', 'name' => 'Level 200', 'level' => 200, 'program_name' => 'lvl-2', 'level_type_id' => 'type-100']);
        DB::table('departments')->insert(['id' => 'computing', 'department_name' => 'Computing', 'school_branch_id' => 'branch-1']);
        DB::table('specialties')->insert([
            ['id' => 'swe', 'specialty_name' => 'Software Engineering', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'computing', 'level_id' => 'lvl-2'],
            ['id' => 'net', 'specialty_name' => 'Networking', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'computing', 'level_id' => 'lvl-2'],
        ]);
        DB::table('system_academic_years')->insert([
            ['id' => 'sys-1', 'name' => '2025-2026', 'year_start' => 2025, 'year_end' => 2026],
            ['id' => 'sys-2', 'name' => '2026-2027', 'year_start' => 2026, 'year_end' => 2027],
        ]);
        DB::table('school_academic_years')->insert([
            ['id' => 'sy-old', 'system_academic_year_id' => 'sys-1', 'specialty_id' => 'swe', 'school_branch_id' => 'branch-1', 'start_date' => now()->subMonths(16)->toDateString(), 'end_date' => now()->subMonths(4)->toDateString()],
            ['id' => 'sy-now', 'system_academic_year_id' => 'sys-2', 'specialty_id' => 'swe', 'school_branch_id' => 'branch-1', 'start_date' => now()->subMonths(3)->toDateString(), 'end_date' => now()->addMonths(9)->toDateString()],
            ['id' => 'sy-net', 'system_academic_year_id' => 'sys-2', 'specialty_id' => 'net', 'school_branch_id' => 'branch-1', 'start_date' => now()->subMonths(3)->toDateString(), 'end_date' => now()->addMonths(9)->toDateString()],
        ]);
        $this->semester('ss-old-1', 'sem-1', 'sy-old', -480, -300);
        $this->semester('ss-now-2', 'sem-2', 'sy-now', 60, 150, false);
        $this->semester('ss-now-1', 'sem-1', 'sy-now', -20, 50);
        $this->semester('ss-net-1', 'sem-1', 'sy-net', -20, 50);

        DB::table('courses')->insert([
            ['id' => 'c-1', 'course_code' => 'SWE201', 'course_title' => 'Data Structures', 'credit' => 4, 'semester_id' => 'sem-1', 'school_branch_id' => 'branch-1', 'status' => 'active'],
            ['id' => 'c-2', 'course_code' => 'SWE203', 'course_title' => 'Databases', 'credit' => 3, 'semester_id' => 'sem-1', 'school_branch_id' => 'branch-1', 'status' => 'active'],
            ['id' => 'c-3', 'course_code' => 'SWE205', 'course_title' => 'Old course', 'credit' => 5, 'semester_id' => 'sem-1', 'school_branch_id' => 'branch-1', 'status' => 'inactive'],
            ['id' => 'c-4', 'course_code' => 'NET201', 'course_title' => 'Routing', 'credit' => 6, 'semester_id' => 'sem-1', 'school_branch_id' => 'branch-1', 'status' => 'active'],
        ]);
        foreach ([['c-1', 'swe'], ['c-2', 'swe'], ['c-3', 'swe'], ['c-4', 'net']] as $i => [$course, $specialty]) {
            DB::table('course_specialties')->insert(['id' => "cs-$i", 'course_id' => $course, 'specialty_id' => $specialty, 'school_branch_id' => 'branch-1']);
        }

        $this->student('stu-1', 'sy-now');
        $this->student('stu-2', null);

        $this->activateStudents();
    }

    private function semester(string $id, string $semesterId, string $year, int $startOffset, int $endOffset, bool $published = true): void
    {
        DB::table('school_semesters')->insert([
            'id' => $id, 'semester_id' => $semesterId, 'school_year_id' => $year, 'school_branch_id' => 'branch-1',
            'start_date' => now()->addDays($startOffset)->toDateString(), 'end_date' => now()->addDays($endOffset)->toDateString(),
            'timetable_published' => $published,
        ]);
    }

    private function student(string $id, ?string $year): void
    {
        DB::table('students')->insert([
            'id' => $id, 'name' => "Student $id", 'first_name' => $id, 'last_name' => 'L',
            'email' => "$id@example.com", 'password' => 'secret', 'username' => $id,
            'school_branch_id' => 'branch-1', 'specialty_id' => 'swe', 'school_academic_year_id' => $year,
            'guardian_id' => 'g', 'student_batch_id' => 'b', 'gender_id' => 'g', 'relationship_id' => 'r', 'student_source_id' => 's',
        ]);
    }

    private function semestersOf(string $studentId): array
    {
        $student = Student::find($studentId);
        Sanctum::actingAs($student);
        return $this->actingAs($student, 'student')
            ->withHeader('X-School-Branch-Id', 'branch-1')
            ->getJson('/api/v1/school-semester/student/semesters')
            ->assertOk()
            ->json('data');
    }

    public function test_a_student_gets_the_semesters_of_their_school_year(): void
    {
        $semesters = $this->semestersOf('stu-1');

        $this->assertSame(['ss-now-1', 'ss-now-2'], array_column($semesters, 'id'));
        [$first, $second] = $semesters;

        $this->assertSame('first semester', $first['semester_name']);
        $this->assertSame('2026-2027', $first['school_year']);
        $this->assertSame('Software Engineering', $first['specialty_name']);
        $this->assertSame('Level 200', $first['level_name']);
        $this->assertSame(now()->subDays(20)->toDateString(), $first['start_date']);
        $this->assertSame('ongoing', $first['status']);
        $this->assertTrue($first['is_current']);
        $this->assertTrue($first['timetable_published']);
        // Active courses of the student's specialty only.
        $this->assertSame(2, $first['courses_count']);
        $this->assertSame(7, $first['total_credits']);

        $this->assertSame('upcoming', $second['status']);
        $this->assertFalse($second['is_current']);
        $this->assertFalse($second['timetable_published']);
        $this->assertSame(0, $second['courses_count']);
    }

    public function test_without_a_school_year_every_year_of_the_specialty_counts_newest_first(): void
    {
        $semesters = $this->semestersOf('stu-2');

        $this->assertSame(['ss-now-1', 'ss-now-2', 'ss-old-1'], array_column($semesters, 'id'));
        $this->assertSame('finished', $semesters[2]['status']);
        $this->assertSame([true, false, false], array_column($semesters, 'is_current'));
    }

    public function test_the_last_finished_semester_is_current_when_nothing_runs_or_is_coming(): void
    {
        DB::table('school_semesters')->whereIn('id', ['ss-now-1', 'ss-now-2'])->delete();

        $semesters = $this->semestersOf('stu-2');

        $this->assertSame(['ss-old-1'], array_column($semesters, 'id'));
        $this->assertTrue($semesters[0]['is_current']);
    }
}
