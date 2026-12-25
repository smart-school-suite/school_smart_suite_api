<?php

namespace Tests\Feature\ExamTimetable;

use App\Services\ExamTimetable\Support\CourseTeachers;
use App\Services\ExamTimetable\Support\ExamSlotDetails;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ExamSlotCourseTeachersTest extends TestCase
{
    use RefreshDatabase;

    private function teacher(string $id, string $first, string $last, string $branch = 'b'): void
    {
        DB::table('teachers')->insert(['id' => $id, 'name' => "$first $last", 'first_name' => $first, 'last_name' => $last, 'password' => 'x', 'email' => "$id@example.test", 'username' => $id, 'gender_id' => 'g', 'school_branch_id' => $branch]);
    }

    private function teaches(string $teacherId, string $courseId, string $branch = 'b'): void
    {
        DB::table('teacher_course_preferences')->insert(['id' => "tc-$teacherId-$courseId", 'teacher_id' => $teacherId, 'course_id' => $courseId, 'school_branch_id' => $branch]);
    }

    public function test_each_slot_gets_the_teachers_of_its_course(): void
    {
        $this->teacher('t1', 'Paul', 'Tabi');
        $this->teacher('t2', 'Brenda', 'Ngwa');
        $this->teacher('t3', 'Eric', 'Fon', 'other');
        $this->teaches('t1', 'c1');
        $this->teaches('t2', 'c1');
        $this->teaches('t3', 'c2', 'other');

        $days = CourseTeachers::attach([
            ['date' => '2026-06-01', 'slots' => [
                ['course_id' => 'c1', 'start_time' => '08:00'],
                ['course_id' => 'c2', 'start_time' => '11:00'],
            ]],
            ['date' => '2026-06-02', 'slots' => []],
        ], 'b');

        $c1 = $days[0]['slots'][0];
        $this->assertSame('08:00', $c1['start_time'], 'The slot keeps its own fields.');
        $this->assertSame(['Brenda Ngwa', 'Paul Tabi'], array_column($c1['teachers'], 'name'));
        $this->assertSame('Brenda', $c1['teachers'][0]['first_name']);
        $this->assertSame([], $days[0]['slots'][1]['teachers'], "Another branch's teacher is not this branch's.");
        $this->assertSame([], $days[1]['slots']);
    }

    public function test_an_empty_timetable_is_returned_as_is(): void
    {
        $this->assertSame([], CourseTeachers::attach([], 'b'));
    }

    public function test_slots_get_the_course_credit_and_hall_location(): void
    {
        DB::table('courses')->insert(['id' => 'c1', 'course_code' => 'C1', 'course_title' => 'One', 'credit' => 4, 'status' => 'active', 'semester_id' => 's', 'school_branch_id' => 'b']);
        DB::table('halls')->insert(['id' => 'h1', 'name' => 'Hall A', 'capacity' => 50, 'location' => 'Block B, first floor', 'school_branch_id' => 'b']);
        $this->teacher('t1', 'Paul', 'Tabi');
        $this->teaches('t1', 'c1');

        $days = ExamSlotDetails::attach([
            ['date' => '2026-06-01', 'slots' => [
                ['course_id' => 'c1', 'halls' => [['hall_id' => 'h1', 'capacity' => 50], ['hall_id' => 'gone', 'capacity' => 10]]],
                ['course_id' => 'missing', 'halls' => []],
            ]],
        ], 'b');

        [$slot, $missing] = $days[0]['slots'];
        $this->assertSame(4.0, $slot['credit']);
        $this->assertSame(['Paul Tabi'], array_column($slot['teachers'], 'name'));
        $this->assertSame('Block B, first floor', $slot['halls'][0]['location']);
        $this->assertSame(50, $slot['halls'][0]['capacity'], 'The hall keeps its own fields.');
        $this->assertNull($slot['halls'][1]['location']);
        $this->assertNull($missing['credit']);
    }
}
