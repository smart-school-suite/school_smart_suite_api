<?php

namespace Tests\Feature\Teacher;

use App\Models\Schooladmin;
use App\Models\Teacher;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** A teacher's details: what they teach, their weekly load, availability and invigilation. */
class TeacherDetailsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        (new RoleSeeder())->run();
        // Only the rows the drawer reads are inserted: the rest of the school is left out.
        Schema::disableForeignKeyConstraints();
        DB::table('school_branches')->insert([
            ['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN'],
            ['id' => 'branch-2', 'school_id' => 'school-1', 'name' => 'Annex', 'abbreviation' => 'AN'],
        ]);
        DB::table('school_admins')->insert(['id' => 'admin-1', 'first_name' => 'Fon', 'last_name' => 'N', 'name' => 'Fon N', 'email' => 'fon@example.com', 'password' => 'x', 'username' => 'fon', 'school_branch_id' => 'branch-1']);
        foreach ([['tea-1', 'branch-1'], ['tea-9', 'branch-2']] as [$id, $branch]) {
            DB::table('teachers')->insert(['id' => $id, 'name' => 'Ada Lovelace', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'password' => 'x', 'username' => $id, 'email' => "$id@example.test", 'gender_id' => 'g', 'school_branch_id' => $branch]);
        }
        DB::table('teacher_avatars')->insert(['id' => Str::uuid(), 'teacher_id' => 'tea-1', 'school_branch_id' => 'branch-1', 'object_key' => 'avatars/tea-1.webp', 'mime_type' => 'image/webp', 'size_bytes' => 10, 'height' => 64, 'width' => 64, 'is_current' => true, 'created_at' => now()]);
        DB::table('levels')->insert(['id' => 'lev-200', 'name' => 'Level 200', 'level' => '200', 'program_name' => 'HND', 'level_type_id' => 'lt-1']);
        DB::table('specialties')->insert(['id' => 'swe', 'specialty_name' => 'Software Engineering', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'dep', 'level_id' => 'lev-200']);
        DB::table('teacher_specialty_preferences')->insert(['id' => Str::uuid(), 'teacher_id' => 'tea-1', 'specialty_id' => 'swe', 'school_branch_id' => 'branch-1']);
        DB::table('courses')->insert([
            ['id' => 'algo', 'course_code' => 'SWE201', 'course_title' => 'Algorithms', 'credit' => 4, 'status' => 'active', 'semester_id' => 'sem-1', 'school_branch_id' => 'branch-1'],
            ['id' => 'net', 'course_code' => 'NET101', 'course_title' => 'Networks', 'credit' => 3, 'status' => 'active', 'semester_id' => 'sem-1', 'school_branch_id' => 'branch-1'],
        ]);
        foreach (['algo', 'net'] as $course) {
            DB::table('teacher_course_preferences')->insert(['id' => Str::uuid(), 'teacher_id' => 'tea-1', 'course_id' => $course, 'school_branch_id' => 'branch-1']);
        }
        // 2 h of Algorithms, 1 h of Networks, a break, and a joint lesson of 1 h 30.
        foreach ([['monday', '08:00', '10:00', 'algo', false], ['tuesday', '10:00', '11:00', 'net', false], ['tuesday', '11:00', '11:30', 'net', true]] as [$day, $start, $end, $course, $break]) {
            DB::table('timetable_slots')->insert(['id' => Str::uuid(), 'day_of_week' => $day, 'start_time' => $start, 'end_time' => $end, 'break' => $break, 'course_id' => $course, 'teacher_id' => 'tea-1', 'school_branch_id' => 'branch-1', 'version_id' => 'v-1', 'hall_id' => 'h-1']);
        }
        DB::table('semester_joint_courses')->insert(['id' => 'sjc-1', 'course_id' => 'algo', 'semester_id' => 'sem-1', 'school_year_id' => 'y-1', 'school_branch_id' => 'branch-1']);
        DB::table('joint_course_slots')->insert(['id' => Str::uuid(), 'day' => 'thursday', 'start_time' => '13:00', 'end_time' => '14:30', 'semester_joint_course_id' => 'sjc-1', 'teacher_id' => 'tea-1', 'hall_id' => 'h-1', 'school_branch_id' => 'branch-1']);
        // Two semesters asked, one answered.
        DB::table('teacher_availabilities')->insert([
            ['id' => 'av-1', 'teacher_id' => 'tea-1', 'school_semester_id' => 's-1', 'school_branch_id' => 'branch-1'],
            ['id' => 'av-2', 'teacher_id' => 'tea-1', 'school_semester_id' => 's-2', 'school_branch_id' => 'branch-1'],
        ]);
        DB::table('teacher_availability_slots')->insert(['id' => Str::uuid(), 'availability_id' => 'av-1', 'day_of_week' => 'monday', 'start_time' => '08:00', 'end_time' => '12:00', 'school_branch_id' => 'branch-1']);
        // Invigilates a past and an upcoming session.
        DB::table('exam_invigilators')->insert(['id' => 'inv-1', 'exam_id' => 'exam-1', 'actorable_id' => 'tea-1', 'actorable_type' => (new Teacher())->getMorphClass(), 'school_branch_id' => 'branch-1']);
        foreach ([['slot-past', -5], ['slot-next', 7]] as [$slot, $days]) {
            $date = now()->addDays($days);
            DB::table('exam_timetable_slots')->insert(['id' => $slot, 'date' => $date->toDateString(), 'start_time' => $date->copy()->setTime(8, 0), 'end_time' => $date->copy()->setTime(10, 0), 'course_id' => 'algo', 'exam_id' => 'exam-1', 'version_id' => 'ev-1', 'school_branch_id' => 'branch-1']);
            DB::table('exam_session_invigs')->insert(['id' => Str::uuid(), 'exam_slot_id' => $slot, 'exam_session_hall_id' => 'esh-1', 'invigilator_id' => 'inv-1', 'school_branch_id' => 'branch-1']);
        }
        Schema::enableForeignKeyConstraints();
        $admin = Schooladmin::find('admin-1');
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');
    }

    public function test_details_show_what_the_teacher_teaches_and_how_much(): void
    {
        $data = $this->getJson('/api/v1/teacher/tea-1')->assertOk()->json('data');
        $overview = $data['overview'];

        $this->assertSame('avatars/tea-1.webp', $overview['avatar']);
        $this->assertSame([['id' => 'swe', 'specialty_name' => 'Software Engineering', 'level_name' => 'Level 200']], $overview['specialties']);
        $this->assertSame(['NET101', 'SWE201'], array_column($overview['courses'], 'course_code'));
        $this->assertSame(3, $overview['schedule']['weekly_sessions']);
        $this->assertSame(270, $overview['schedule']['weekly_minutes']);
        $this->assertSame(1, $overview['schedule']['joint_sessions']);
        $this->assertSame(2, $overview['schedule']['course_count']);
        $this->assertSame(['monday', 'tuesday', 'thursday'], $overview['schedule']['days']);
        $this->assertSame(['semester_count' => 2, 'given_count' => 1], $overview['availability']);
        $this->assertSame(['session_count' => 2, 'next_session_date' => now()->addDays(7)->toDateString()], $overview['invigilation']);
    }

    public function test_a_teacher_of_another_school_is_not_found(): void
    {
        $this->getJson('/api/v1/teacher/tea-9')->assertNotFound();
    }
}
