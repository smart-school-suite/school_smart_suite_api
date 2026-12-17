<?php

namespace Tests\Feature\JointCourse;

use App\Exceptions\AppException;
use App\Services\JointCourse\JointCourseTimetableService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The joint courses a specialty's semester timetable takes in when it is
 * generated, and whether each already has its time on the joint course
 * timetable.
 */
class SchoolSemesterJointCoursesTest extends TestCase
{
    use RefreshDatabase;

    private object $school;

    protected function setUp(): void
    {
        parent::setUp();
        $this->school = (object) ['id' => 'branch-1'];

        DB::table('school_branches')->insert(['id' => 'branch-1', 'name' => 'Main', 'abbreviation' => 'M', 'school_id' => 'school-1']);
        DB::table('semesters')->insert(['id' => 'sem-1', 'name' => 'First Semester', 'count' => 1, 'program_name' => 'FIS']);
        DB::table('system_academic_years')->insert(['id' => 'sys-1', 'name' => '2026/2027', 'year_start' => 2026, 'year_end' => 2027]);
        DB::table('level_types')->insert(['id' => 'type-100', 'name' => '100-Level Start', 'program_name' => 'level_start_100', 'description' => '-']);
        DB::table('levels')->insert(['id' => 'lvl-2', 'name' => 'Level 200', 'level' => 200, 'program_name' => 'lvl-2', 'level_type_id' => 'type-100']);
        DB::table('departments')->insert(['id' => 'computing', 'department_name' => 'Computing', 'school_branch_id' => 'branch-1']);

        foreach (['swe' => 'Software Engineering', 'acc' => 'Accounting', 'net' => 'Networking'] as $id => $name) {
            DB::table('specialties')->insert(['id' => $id, 'specialty_name' => $name, 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'computing', 'level_id' => 'lvl-2']);
            DB::table('school_academic_years')->insert(['id' => "sy-$id", 'system_academic_year_id' => 'sys-1', 'specialty_id' => $id, 'school_branch_id' => 'branch-1', 'start_date' => now()->subMonth()->toDateString(), 'end_date' => now()->addMonths(8)->toDateString()]);
            DB::table('school_semesters')->insert(['id' => "ss-$id", 'semester_id' => 'sem-1', 'school_year_id' => "sy-$id", 'school_branch_id' => 'branch-1', 'start_date' => now()->subMonth()->toDateString(), 'end_date' => now()->addMonths(3)->toDateString()]);
        }

        DB::table('courses')->insert([
            ['id' => 'c-math', 'course_code' => 'MTH201', 'course_title' => 'Mathematics II', 'credit' => 4, 'semester_id' => 'sem-1', 'school_branch_id' => 'branch-1', 'status' => 'active'],
            ['id' => 'c-eng', 'course_code' => 'ENG201', 'course_title' => 'English', 'credit' => 2, 'semester_id' => 'sem-1', 'school_branch_id' => 'branch-1', 'status' => 'active'],
            ['id' => 'c-law', 'course_code' => 'LAW201', 'course_title' => 'Business Law', 'credit' => 2, 'semester_id' => 'sem-1', 'school_branch_id' => 'branch-1', 'status' => 'active'],
        ]);
        DB::table('teachers')->insert(['id' => 'tea-1', 'name' => 'Mr. Tabi', 'first_name' => 'Tabi', 'last_name' => 'T', 'password' => 'x', 'username' => 'tabi', 'email' => 'tabi@example.test', 'gender_id' => 'g', 'school_branch_id' => 'branch-1']);
        DB::table('halls')->insert(['id' => 'hall-1', 'name' => 'Amphi 300', 'capacity' => 300, 'status' => 'available', 'school_branch_id' => 'branch-1']);

        // Mathematics II: SWE + ACC, has a time. English: SWE + NET, no time yet.
        // Business Law: ACC + NET only, so not part of SWE's timetable.
        $this->jointCourse('jc-math', 'c-math', ['swe', 'acc']);
        $this->jointCourse('jc-eng', 'c-eng', ['swe', 'net']);
        $this->jointCourse('jc-law', 'c-law', ['acc', 'net']);
        DB::table('joint_course_slots')->insert([
            'id' => 'slot-1', 'semester_joint_course_id' => 'jc-math', 'day' => 'monday', 'start_time' => '15:00:00', 'end_time' => '17:00:00',
            'teacher_id' => 'tea-1', 'hall_id' => 'hall-1', 'school_branch_id' => 'branch-1', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function jointCourse(string $id, string $courseId, array $specialties): void
    {
        DB::table('semester_joint_courses')->insert(['id' => $id, 'course_id' => $courseId, 'semester_id' => 'sem-1', 'school_year_id' => 'sys-1', 'school_branch_id' => 'branch-1']);
        foreach ($specialties as $specialty) {
            DB::table('semester_joint_course_refs')->insert(['id' => "$id-$specialty", 'semester_joint_course_id' => $id, 'school_semester_id' => "ss-$specialty", 'school_branch_id' => 'branch-1']);
        }
    }

    public function test_it_lists_the_joint_courses_of_the_semester_with_their_times(): void
    {
        $result = app(JointCourseTimetableService::class)->forSchoolSemester($this->school, 'ss-swe');

        $this->assertSame(['course_count' => 2, 'configured_count' => 1, 'not_configured_count' => 1, 'ready' => false], $result['summary']);
        $this->assertSame(['sys-1', 'sem-1'], [$result['term']['school_year_id'], $result['term']['semester_id']]);

        [$english, $math] = $result['courses'];
        // Courses still needing a time come first.
        $this->assertSame(['English', 'not_configured', []], [$english['course']['title'], $english['status'], $english['slots']]);
        $this->assertSame(['Networking · Level 200'], array_column($english['shared_with'], 'label'));

        $this->assertSame('configured', $math['status']);
        $this->assertSame(['Accounting · Level 200'], array_column($math['shared_with'], 'label'));
        $this->assertSame(
            ['monday', '15:00', '17:00', 'Mr. Tabi', 'Amphi 300'],
            [$math['slots'][0]['day'], $math['slots'][0]['start_time'], $math['slots'][0]['end_time'], $math['slots'][0]['teacher']['name'], $math['slots'][0]['hall']['name']]
        );
    }

    public function test_a_semester_whose_joint_courses_all_have_times_is_ready(): void
    {
        DB::table('joint_course_slots')->insert([
            'id' => 'slot-2', 'semester_joint_course_id' => 'jc-eng', 'day' => 'tuesday', 'start_time' => '08:00:00', 'end_time' => '10:00:00',
            'teacher_id' => 'tea-1', 'hall_id' => 'hall-1', 'school_branch_id' => 'branch-1', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $summary = app(JointCourseTimetableService::class)->forSchoolSemester($this->school, 'ss-swe')['summary'];

        $this->assertTrue($summary['ready']);
        $this->assertSame(2, $summary['configured_count']);
    }

    public function test_a_semester_without_joint_courses_is_empty(): void
    {
        DB::table('semester_joint_course_refs')->where('school_semester_id', 'ss-swe')->delete();

        $result = app(JointCourseTimetableService::class)->forSchoolSemester($this->school, 'ss-swe');

        $this->assertSame([], $result['courses']);
        $this->assertTrue($result['summary']['ready']);
    }

    public function test_another_schools_semester_is_not_found(): void
    {
        $this->expectException(AppException::class);
        app(JointCourseTimetableService::class)->forSchoolSemester((object) ['id' => 'branch-2'], 'ss-swe');
    }
}
