<?php

namespace Tests\Feature\SemesterTimetable;

use App\Services\SemesterTimetable\SemesterTimetableHelperService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Teachers of a semester's specialty (reached through its school year),
 * with what a teacher card shows.
 */
class SemesterTeachersTest extends TestCase
{
    use RefreshDatabase;

    private function teacher(string $id, string $name): void
    {
        DB::table('teachers')->insert([
            'id' => $id, 'name' => $name, 'first_name' => $name, 'last_name' => 'T', 'password' => 'x',
            'username' => strtolower($name), 'email' => "{$id}@example.test", 'gender_id' => 'g', 'school_branch_id' => 'b',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('school_academic_years')->insert(['id' => 'sy', 'start_date' => '2026-09-01', 'end_date' => '2027-07-01', 'specialty_id' => 'swe', 'system_academic_year_id' => 'say', 'school_branch_id' => 'b']);
        DB::table('school_semesters')->insert(['id' => 'ss', 'start_date' => '2026-09-01', 'end_date' => '2027-01-31', 'semester_id' => 'sem1', 'school_year_id' => 'sy', 'school_branch_id' => 'b']);

        foreach (['swe' => 'Software Engineering', 'other' => 'Networking'] as $id => $name) {
            DB::table('specialties')->insert(['id' => $id, 'specialty_name' => $name, 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'b', 'department_id' => 'd', 'level_id' => 'l']);
        }

        $this->teacher('t1', 'Abel');
        $this->teacher('t2', 'Bih');
        $this->teacher('t3', 'Che');
        DB::table('teacher_specialty_preferences')->insert([
            ['id' => 'p1', 'teacher_id' => 't1', 'specialty_id' => 'swe', 'school_branch_id' => 'b'],
            ['id' => 'p2', 'teacher_id' => 't2', 'specialty_id' => 'swe', 'school_branch_id' => 'b'],
            ['id' => 'p3', 'teacher_id' => 't3', 'specialty_id' => 'other', 'school_branch_id' => 'b'],
            ['id' => 'p4', 'teacher_id' => 't1', 'specialty_id' => 'other', 'school_branch_id' => 'b'],
        ]);

        // Abel teaches one course of this semester and specialty, and one elsewhere.
        DB::table('courses')->insert([
            ['id' => 'c1', 'course_code' => 'SWE101', 'course_title' => 'Algorithms', 'credit' => 3, 'semester_id' => 'sem1', 'school_branch_id' => 'b'],
            ['id' => 'c2', 'course_code' => 'SWE201', 'course_title' => 'Networks', 'credit' => 3, 'semester_id' => 'sem2', 'school_branch_id' => 'b'],
        ]);
        DB::table('course_specialties')->insert([
            ['id' => 'cs1', 'course_id' => 'c1', 'specialty_id' => 'swe', 'school_branch_id' => 'b'],
            ['id' => 'cs2', 'course_id' => 'c2', 'specialty_id' => 'swe', 'school_branch_id' => 'b'],
        ]);
        DB::table('teacher_course_preferences')->insert([
            ['id' => 'tc1', 'teacher_id' => 't1', 'course_id' => 'c1', 'school_branch_id' => 'b'],
            ['id' => 'tc2', 'teacher_id' => 't1', 'course_id' => 'c2', 'school_branch_id' => 'b'],
        ]);
    }

    public function test_only_teachers_of_the_semester_specialty_are_listed(): void
    {
        $teachers = app(SemesterTimetableHelperService::class)->getTeachers((object) ['id' => 'b'], 'ss');

        $this->assertEqualsCanonicalizing(['t1', 't2'], $teachers->pluck('id')->all());
    }

    public function test_each_teacher_carries_teacher_card_fields(): void
    {
        $abel = app(SemesterTimetableHelperService::class)->getTeachers((object) ['id' => 'b'], 'ss')->firstWhere('id', 't1');

        $this->assertSame('Abel', $abel['name']);
        $this->assertSame('abel', $abel['username']);
        $this->assertSame(1, $abel['num_assigned_courses']);
        $this->assertSame(2, $abel['num_assigned_specialties']);
        $this->assertCount(0, $abel['qualifications']);
        $this->assertCount(0, $abel['levels']);
        // Kept for older clients.
        $this->assertSame('t1', $abel['teacher_id']);
        $this->assertSame('Abel', $abel['teacher_name']);
        $this->assertSame(1, $abel['courses_count']);
    }

    public function test_semester_courses_carry_course_card_fields(): void
    {
        DB::table('courses')->insert(['id' => 'c3', 'course_code' => 'SWE102', 'course_title' => 'Databases', 'credit' => 4, 'semester_id' => 'sem1', 'school_branch_id' => 'b']);
        DB::table('course_specialties')->insert(['id' => 'cs3', 'course_id' => 'c3', 'specialty_id' => 'swe', 'school_branch_id' => 'b']);

        $courses = collect(app(SemesterTimetableHelperService::class)->getCourses((object) ['id' => 'b'], ['school_semester_id' => 'ss']))->keyBy('id');

        $this->assertEqualsCanonicalizing(['c1', 'c3'], $courses->keys()->all());
        $this->assertSame('Algorithms', $courses['c1']['course_title']);
        $this->assertSame(3, $courses['c1']['course_credit']);
        $this->assertSame('assigned', $courses['c1']['assignment_status']);
        $this->assertSame(['t1'], array_column($courses['c1']['teachers'], 'id'));
        $this->assertSame('unassigned', $courses['c3']['assignment_status']);
        $this->assertSame([], $courses['c3']['teachers']);
        $this->assertArrayNotHasKey('teacher_course_preference', $courses['c1']);

        // Courses of one teacher keep the same shape.
        $mine = collect(app(SemesterTimetableHelperService::class)->getCourses((object) ['id' => 'b'], ['school_semester_id' => 'ss', 'teacher_id' => 't1']));
        $this->assertSame(['c1'], $mine->pluck('id')->all());
        $this->assertSame('assigned', $mine->first()['assignment_status']);
    }

    public function test_each_teacher_carries_the_hours_taught_elsewhere(): void
    {
        $this->mock(\App\Services\SemesterTimetable\Support\ActiveCommitments::class)
            ->shouldReceive('busyPeriodsForGeneration')
            ->andReturn([
                'teacher_busy_periods' => [
                    ['teacher_id' => 't1', 'day' => 'monday', 'start_time' => '08:00', 'end_time' => '10:00'],
                    ['teacher_id' => 't1', 'day' => 'friday', 'start_time' => '13:00', 'end_time' => '13:30'],
                ],
                'hall_busy_periods' => [],
            ]);

        $teachers = app(SemesterTimetableHelperService::class)->getTeachers((object) ['id' => 'b'], 'ss')->keyBy('id');

        $this->assertEquals(2.5, $teachers['t1']['busy_hours_elsewhere']);
        $this->assertEquals(0, $teachers['t2']['busy_hours_elsewhere']);
        $this->assertEquals(['monday' => 2, 'friday' => 0.5], (array) $teachers['t1']['busy_hours_by_day']);
        $this->assertEquals([], (array) $teachers['t2']['busy_hours_by_day']);
    }
}
