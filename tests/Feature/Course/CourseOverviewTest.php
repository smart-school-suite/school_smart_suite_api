<?php

namespace Tests\Feature\Course;

use App\Services\Course\CourseService;
use App\Services\JointCourse\JointCourseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The course details drawers: who teaches a course, its weekly load, exams and resits. */
class CourseOverviewTest extends TestCase
{
    use RefreshDatabase;

    private object $school;

    protected function setUp(): void
    {
        parent::setUp();
        $this->school = (object) ['id' => 'branch-1'];
        // Only the rows these counts read are inserted: the rest of the school is left out.
        Schema::disableForeignKeyConstraints();
        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('courses')->insert([
            ['id' => 'algo', 'course_code' => 'SWE201', 'course_title' => 'Algorithms', 'credit' => 4, 'status' => 'active', 'semester_id' => 'sem-1', 'school_branch_id' => 'branch-1'],
            ['id' => 'idle', 'course_code' => 'SWE299', 'course_title' => 'Seminar', 'credit' => 1, 'status' => 'active', 'semester_id' => 'sem-1', 'school_branch_id' => 'branch-1'],
        ]);
        foreach ([['tea-1', 'Ada', 'Lovelace'], ['tea-2', 'Alan', 'Turing'], ['tea-3', 'Grace', 'Hopper']] as [$id, $first, $last]) {
            DB::table('teachers')->insert(['id' => $id, 'name' => "$first $last", 'first_name' => $first, 'last_name' => $last, 'password' => 'x', 'username' => $id, 'email' => "$id@example.test", 'gender_id' => 'g', 'school_branch_id' => 'branch-1']);
        }
        foreach (['tea-2', 'tea-1'] as $teacher) {
            DB::table('teacher_course_preferences')->insert(['id' => Str::uuid(), 'teacher_id' => $teacher, 'course_id' => 'algo', 'school_branch_id' => 'branch-1']);
        }
        // Two lessons and a break in the active semester timetable: 2 h + 1 h 30.
        foreach ([['monday', '08:00', '10:00', false], ['wednesday', '10:00', '11:30', false], ['wednesday', '11:30', '12:00', true]] as [$day, $start, $end, $break]) {
            DB::table('timetable_slots')->insert(['id' => Str::uuid(), 'day_of_week' => $day, 'start_time' => $start, 'end_time' => $end, 'break' => $break, 'course_id' => 'algo', 'teacher_id' => 'tea-1', 'school_branch_id' => 'branch-1', 'version_id' => 'v-1', 'hall_id' => 'h-1']);
        }
        // One joint lesson: 1 h, taught by someone else.
        DB::table('semester_joint_courses')->insert(['id' => 'sjc-1', 'course_id' => 'algo', 'semester_id' => 'sem-1', 'school_year_id' => 'y-1', 'school_branch_id' => 'branch-1']);
        DB::table('joint_course_slots')->insert(['id' => Str::uuid(), 'day' => 'friday', 'start_time' => '13:00', 'end_time' => '14:00', 'semester_joint_course_id' => 'sjc-1', 'teacher_id' => 'tea-3', 'hall_id' => 'h-1', 'school_branch_id' => 'branch-1']);
        // A past paper and an upcoming one.
        foreach ([now()->subDays(20), now()->addDays(10)] as $date) {
            DB::table('exam_timetable_slots')->insert(['id' => Str::uuid(), 'date' => $date->toDateString(), 'start_time' => $date->copy()->setTime(8, 0), 'end_time' => $date->copy()->setTime(10, 0), 'course_id' => 'algo', 'exam_id' => 'exam-1', 'version_id' => 'ev-1', 'school_branch_id' => 'branch-1']);
        }
        foreach (['cand-1', 'cand-2', 'cand-2'] as $candidate) {
            DB::table('exam_scores')->insert(['id' => Str::uuid(), 'candidate_id' => $candidate, 'course_id' => 'algo', 'exam_id' => 'exam-1', 'score' => 12, 'grade_id' => 'g-1', 'school_branch_id' => 'branch-1']);
        }
        DB::table('student_resits')->insert(['id' => Str::uuid(), 'student_id' => 'stu-1', 'course_id' => 'algo', 'exam_id' => 'exam-1', 'school_branch_id' => 'branch-1']);
        Schema::enableForeignKeyConstraints();
    }

    public function test_course_details_name_its_teachers_weekly_load_exams_and_resits(): void
    {
        $overview = app(CourseService::class)->courseDetails('algo', $this->school)->toArray()['overview'];

        $this->assertSame(['Ada Lovelace', 'Alan Turing'], array_column($overview['teachers'], 'name'));
        $this->assertSame(3, $overview['schedule']['weekly_sessions']);
        $this->assertSame(270, $overview['schedule']['weekly_minutes']);
        $this->assertSame(1, $overview['schedule']['joint_sessions']);
        $this->assertSame(2, $overview['schedule']['scheduled_teacher_count']);
        $this->assertSame(['monday', 'wednesday', 'friday'], $overview['schedule']['days']);
        $this->assertSame(2, $overview['exams']['paper_count']);
        $this->assertSame(now()->addDays(10)->toDateString(), $overview['exams']['next_paper_date']);
        $this->assertSame(2, $overview['exams']['graded_count']);
        $this->assertSame(1, $overview['resit_count']);
    }

    public function test_joint_course_details_carry_the_same_overview(): void
    {
        $overview = app(JointCourseService::class)->getJointCourseDetails('algo', $this->school)->toArray()['overview'];

        $this->assertSame(270, $overview['schedule']['weekly_minutes']);
        $this->assertCount(2, $overview['teachers']);
    }

    public function test_a_course_nobody_uses_yet_has_an_empty_overview(): void
    {
        $overview = app(CourseService::class)->courseDetails('idle', $this->school)->toArray()['overview'];

        $this->assertSame([], $overview['teachers']);
        $this->assertSame(0, $overview['schedule']['weekly_sessions']);
        $this->assertSame([], $overview['schedule']['days']);
        $this->assertSame(['paper_count' => 0, 'next_paper_date' => null, 'graded_count' => 0], $overview['exams']);
        $this->assertSame(0, $overview['resit_count']);
    }
}
