<?php

namespace Tests\Feature\Course;

use App\Exceptions\AppException;
use App\Services\Course\CourseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StudentCoursesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('school_branches')->insert(['id' => 'branch-1', 'name' => 'Main', 'abbreviation' => 'M', 'school_id' => 'school-1']);
        DB::table('semesters')->insert([
            ['id' => 'sem-1', 'name' => 'First Semester', 'count' => 1, 'program_name' => 'FIS'],
            ['id' => 'sem-2', 'name' => 'Second Semester', 'count' => 2, 'program_name' => 'SES'],
        ]);
        DB::table('level_types')->insert(['id' => 'type-100', 'name' => '100-Level Start', 'program_name' => 'level_start_100', 'description' => '-']);
        DB::table('levels')->insert(['id' => 'lvl-1', 'name' => 'Level 100', 'level' => 100, 'program_name' => 'lvl-1', 'level_type_id' => 'type-100']);
        DB::table('departments')->insert(['id' => 'computing', 'department_name' => 'Computing', 'school_branch_id' => 'branch-1']);
        DB::table('specialties')->insert(['id' => 'swe-1', 'specialty_name' => 'Software Engineering', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'computing', 'level_id' => 'lvl-1']);

        $this->student('stu-1', 'swe-1');
        $this->course('c-1', 'SWE101', 'sem-1');
        $this->course('c-2', 'SWE102', 'sem-2');
    }

    private function student(string $id, string $specialty): void
    {
        DB::table('students')->insert([
            'id' => $id, 'name' => 'Ada Lovelace', 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => "$id@example.com", 'password' => 'secret', 'username' => $id,
            'school_branch_id' => 'branch-1', 'specialty_id' => $specialty,
            'guardian_id' => 'g', 'student_batch_id' => 'b', 'gender_id' => 'g', 'relationship_id' => 'r', 'student_source_id' => 's',
        ]);
    }

    private function course(string $id, string $code, string $semester): void
    {
        DB::table('courses')->insert(['id' => $id, 'course_code' => $code, 'course_title' => $code, 'credit' => 3, 'semester_id' => $semester, 'school_branch_id' => 'branch-1', 'status' => 'active']);
        DB::table('course_specialties')->insert(['id' => "cs-$id", 'course_id' => $id, 'specialty_id' => 'swe-1', 'school_branch_id' => 'branch-1']);
    }

    private function service(): CourseService
    {
        return app(CourseService::class);
    }

    private function school(): object
    {
        return (object) ['id' => 'branch-1'];
    }

    public function test_a_student_gets_their_specialty_courses_without_a_level_of_their_own(): void
    {
        $semesters = $this->service()->getAllCoursesByStudentId($this->school(), 'stu-1');

        $this->assertEqualsCanonicalizing(['sem-1', 'sem-2'], array_column($semesters, 'semesterId'));
    }

    public function test_a_student_gets_their_courses_for_one_semester(): void
    {
        $courses = $this->service()->getCoursesByStudentIdSemesterId($this->school(), 'stu-1', 'sem-1');

        $this->assertSame(['SWE101'], $courses->pluck('course_code')->all());
    }

    public function test_a_student_without_a_specialty_is_refused(): void
    {
        $this->student('stu-2', '');

        $this->expectException(AppException::class);
        $this->service()->getCoursesByStudentIdSemesterId($this->school(), 'stu-2', 'sem-1');
    }
}
