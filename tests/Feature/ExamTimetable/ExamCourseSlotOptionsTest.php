<?php

namespace Tests\Feature\ExamTimetable;

use App\Models\Teacher;
use App\Services\ExamTimetable\ExamCourseSlotOptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The times offered for a requested exam time are checked as generation
 * would place them, halls and invigilators included.
 */
class ExamCourseSlotOptionsTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2099-12-07';

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('exam_types')->insert(['id' => 'final', 'exam_name' => 'Final', 'semester' => 'first', 'type' => 'exam', 'program_name' => 'HND', 'semester_id' => 'sem-1']);
        DB::table('school_academic_years')->insert(['id' => 'sy', 'start_date' => '2099-09-01', 'end_date' => '2100-06-30', 'specialty_id' => 'swe', 'system_academic_year_id' => 'y', 'school_branch_id' => 'b']);
        DB::table('specialties')->insert(['id' => 'swe', 'specialty_name' => 'Software Engineering', 'school_branch_id' => 'b', 'level_id' => 'l', 'department_id' => 'd', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active']);
        DB::table('exams')->insert([
            ['id' => 'exam', 'school_branch_id' => 'b', 'exam_type_id' => 'final', 'school_year_id' => 'sy', 'start_date' => self::DAY, 'end_date' => '2099-12-08'],
            ['id' => 'other', 'school_branch_id' => 'b', 'exam_type_id' => 'final', 'school_year_id' => 'sy', 'start_date' => self::DAY, 'end_date' => '2099-12-08'],
        ]);
        DB::table('courses')->insert([
            ['id' => 'algo', 'course_code' => 'A1', 'course_title' => 'Algorithms', 'credit' => 3, 'school_branch_id' => 'b', 'semester_id' => 'sem-1'],
            ['id' => 'db', 'course_code' => 'D1', 'course_title' => 'Databases', 'credit' => 3, 'school_branch_id' => 'b', 'semester_id' => 'sem-1'],
            ['id' => 'net', 'course_code' => 'N1', 'course_title' => 'Networks', 'credit' => 3, 'school_branch_id' => 'b', 'semester_id' => 'sem-1'],
        ]);
        DB::table('course_specialties')->insert([
            ['id' => 'cs1', 'course_id' => 'algo', 'specialty_id' => 'swe', 'school_branch_id' => 'b'],
            ['id' => 'cs2', 'course_id' => 'db', 'specialty_id' => 'swe', 'school_branch_id' => 'b'],
            ['id' => 'cs3', 'course_id' => 'net', 'specialty_id' => 'swe', 'school_branch_id' => 'b'],
        ]);

        // 60 candidates: two halls are needed, so two invigilators.
        foreach (range(1, 60) as $i) {
            DB::table('exam_candidates')->insert(['id' => "c{$i}", 'student_id' => "s{$i}", 'exam_id' => 'exam', 'school_branch_id' => 'b']);
        }
        DB::table('hall_types')->insert(['id' => 'ht', 'name' => 'Exam', 'key' => 'exam.hall']);
        DB::table('halls')->insert([
            ['id' => 'h1', 'name' => 'Main Hall', 'capacity' => 40, 'status' => 'available', 'school_branch_id' => 'b'],
            ['id' => 'h2', 'name' => 'Annex', 'capacity' => 30, 'status' => 'available', 'school_branch_id' => 'b'],
        ]);
        DB::table('school_hall_types')->insert([
            ['id' => 'sht1', 'hall_id' => 'h1', 'hall_type_id' => 'ht', 'school_branch_id' => 'b'],
            ['id' => 'sht2', 'hall_id' => 'h2', 'hall_type_id' => 'ht', 'school_branch_id' => 'b'],
        ]);

        foreach (['t1' => 'Ada', 't2' => 'Ben', 't3' => 'Cleo'] as $id => $name) {
            DB::table('teachers')->insert(['id' => $id, 'name' => $name, 'first_name' => $name, 'last_name' => 'T', 'password' => 'x', 'username' => $id, 'email' => "{$id}@example.test", 'gender_id' => 'g', 'school_branch_id' => 'b']);
            DB::table('exam_invigilators')->insert(['id' => "inv-{$id}", 'school_branch_id' => 'b', 'exam_id' => 'exam', 'actorable_id' => $id, 'actorable_type' => Teacher::class]);
        }
        // Ada teaches Algorithms, so she never invigilates it.
        DB::table('teacher_course_preferences')->insert(['id' => 'p', 'teacher_id' => 't1', 'course_id' => 'algo', 'school_branch_id' => 'b']);
    }

    private function constraints(array $extra = []): array
    {
        return [
            'operational_period' => ['start_time' => '08:00', 'end_time' => '12:00'],
            'session_duration' => ['duration' => 120],
            ...$extra,
        ];
    }

    private function slotOptions(array $courses, array $extra = []): array
    {
        return app(ExamCourseSlotOptionService::class)->options((object) ['id' => 'b'], 'exam', [
            ...$this->constraints($extra),
            'course_ids' => $courses,
            'dates' => [self::DAY],
        ]);
    }

    private function option(array $result, string $course, string $start): array
    {
        $entry = collect($result['courses'])->firstWhere('course_id', $course);
        return collect($entry['dates'][0]['options'])->firstWhere('start_time', $start);
    }

    /** Another exam's active timetable uses the Main Hall and Ben from 08:00 to 10:00. */
    private function otherExamUsesMainHallAndBen(): void
    {
        DB::table('exam_timetable_versions')->insert(['id' => 'v-other', 'version_number' => 1, 'label' => 'Version 1', 'exam_id' => 'other', 'school_branch_id' => 'b', 'scheduler_status' => 'optimal']);
        DB::table('exam_timetable_slots')->insert(['id' => 'slot', 'date' => self::DAY, 'start_time' => '08:00:00', 'end_time' => '10:00:00', 'course_id' => 'x', 'version_id' => 'v-other', 'exam_id' => 'other', 'school_branch_id' => 'b']);
        DB::table('exam_session_halls')->insert(['id' => 'sh', 'candidate_count' => 40, 'exam_slot_id' => 'slot', 'specialty_id' => 'x', 'hall_id' => 'h1', 'school_branch_id' => 'b']);
        DB::table('exam_invigilators')->insert(['id' => 'inv-other-t2', 'school_branch_id' => 'b', 'exam_id' => 'other', 'actorable_id' => 't2', 'actorable_type' => Teacher::class]);
        DB::table('exam_session_invigs')->insert(['id' => 'si', 'exam_slot_id' => 'slot', 'exam_session_hall_id' => 'sh', 'invigilator_id' => 'inv-other-t2', 'school_branch_id' => 'b']);
    }

    public function test_a_free_time_comes_with_halls_seating_everyone_and_an_invigilator_each(): void
    {
        $result = $this->slotOptions(['db']);
        $option = $this->option($result, 'db', '08:00');

        $this->assertTrue($option['available']);
        $this->assertSame(60, array_sum(array_column($option['halls'], 'candidate_count')));
        $this->assertCount(2, $option['halls']);
        foreach ($option['halls'] as $hall) {
            $this->assertCount(1, $hall['invigilators']);
        }
        // 08:00 to 12:00 fits two-hour exams starting at 08:00, 09:00 and 10:00.
        $this->assertSame(['08:00', '09:00', '10:00'], array_column($result['courses'][0]['dates'][0]['options'], 'start_time'));
    }

    public function test_a_time_when_another_exam_has_the_main_hall_lacks_seats(): void
    {
        $this->otherExamUsesMainHallAndBen();

        $option = $this->option($this->slotOptions(['db']), 'db', '08:00');

        $this->assertFalse($option['available']);
        $this->assertSame('halls', $option['reasons'][0]['key']);
        $this->assertStringContainsString('30 of 60', $option['reasons'][0]['message']);
        $this->assertTrue($this->option($this->slotOptions(['db']), 'db', '10:00')['available']);
    }

    public function test_a_teacher_of_the_course_is_not_counted_as_a_free_invigilator(): void
    {
        $this->otherExamUsesMainHallAndBen();
        // A bigger Annex seats everyone, so seats are not the problem; Ben is busy and Ada teaches Algorithms.
        DB::table('halls')->where('id', 'h2')->update(['capacity' => 60]);

        $algo = $this->option($this->slotOptions(['algo'], ['candidates_per_invigilator' => 30]), 'algo', '08:00');
        $db = $this->option($this->slotOptions(['db'], ['candidates_per_invigilator' => 30]), 'db', '08:00');

        $this->assertFalse($algo['available']);
        $this->assertSame('invigilators', $algo['reasons'][0]['key']);
        $this->assertStringContainsString('1 of 2', $algo['reasons'][0]['message']);
        $this->assertTrue($db['available']);
        $this->assertEqualsCanonicalizing(['inv-t1', 'inv-t3'], array_column($db['halls'][0]['invigilators'], 'invigilator_id'));
    }

    public function test_another_courses_request_is_placed_first_and_blocks_its_time(): void
    {
        $result = $this->slotOptions(['algo', 'db'], [
            'course_requested_slot' => [['course_id' => 'algo', 'date' => self::DAY, 'start_time' => '08:00', 'end_time' => '10:00']],
        ]);

        $db = $this->option($result, 'db', '09:00');
        $this->assertFalse($db['available']);
        $this->assertSame('clash', $db['reasons'][0]['key']);
        $this->assertStringContainsString('Algorithms 08:00–10:00', $db['reasons'][0]['message']);
        $this->assertTrue($this->option($result, 'db', '10:00')['available']);
        // A course's own request is what is being chosen, so it blocks nothing for itself.
        $this->assertTrue($this->option($result, 'algo', '08:00')['available']);
    }

    public function test_the_exams_per_day_limit_closes_a_full_date(): void
    {
        $result = $this->slotOptions(['db'], [
            'course_requested_slot' => [['course_id' => 'algo', 'date' => self::DAY, 'start_time' => '08:00', 'end_time' => '10:00']],
            'student_daily_load_range' => ['min_sessions' => 0, 'max_sessions' => 1],
        ]);

        $option = $this->option($result, 'db', '10:00');
        $this->assertFalse($option['available']);
        $this->assertSame('daily_load', $option['reasons'][0]['key']);
    }

    public function test_a_free_time_lists_hall_groups_seats_and_free_invigilators(): void
    {
        // A third hall seats everyone alone: it is offered first, then the pair.
        DB::table('halls')->insert(['id' => 'h3', 'name' => 'Great Hall', 'capacity' => 80, 'status' => 'available', 'school_branch_id' => 'b']);
        DB::table('school_hall_types')->insert(['id' => 'sht3', 'hall_id' => 'h3', 'hall_type_id' => 'ht', 'school_branch_id' => 'b']);

        $option = $this->option($this->slotOptions(['algo'], ['candidates_per_invigilator' => 30]), 'algo', '08:00');

        $this->assertSame([['h3'], ['h1', 'h2']], array_column($option['hall_groups'], 'hall_ids'));
        $this->assertSame([80, 70], array_column($option['hall_groups'], 'seats'));
        $this->assertSame([20, 10], array_column($option['hall_groups'], 'spare'));
        // 60 in one hall needs 2; 40 and 20 in two halls need 2 and 1.
        $this->assertSame([2, 3], array_column($option['hall_groups'], 'invigilators_needed'));
        // The Great Hall with a smaller hall is never offered: it does not need the other.
        $this->assertCount(2, $option['hall_groups']);
        $this->assertCount(3, $option['hall_seats']);
        // Ada teaches Algorithms.
        $this->assertEqualsCanonicalizing(['inv-t2', 'inv-t3'], $option['free_invigilator_ids']);
    }

    public function test_a_hall_in_use_has_no_free_seats_and_is_left_out_of_groups(): void
    {
        $this->otherExamUsesMainHallAndBen();
        DB::table('halls')->where('id', 'h2')->update(['capacity' => 60]);

        $option = $this->option($this->slotOptions(['db']), 'db', '08:00');

        $this->assertSame(0, collect($option['hall_seats'])->firstWhere('hall_id', 'h1')['seats_free']);
        $this->assertSame([['h2']], array_column($option['hall_groups'], 'hall_ids'));
        $this->assertNotContains('inv-t2', $option['free_invigilator_ids']);
    }

    public function test_a_blocked_time_lists_no_halls(): void
    {
        $result = $this->slotOptions(['db'], [
            'course_requested_slot' => [['course_id' => 'algo', 'date' => self::DAY, 'start_time' => '08:00', 'end_time' => '10:00']],
        ]);

        $option = $this->option($result, 'db', '09:00');
        $this->assertSame([], $option['hall_groups']);
        $this->assertSame([], $option['hall_seats']);
    }

    public function test_the_endpoint_requires_courses_and_dates(): void
    {
        $this->withoutMiddleware();

        $this->postJson('/api/v1/exam-timetable/exam/exam/course-slot-options', [...$this->constraints(), 'course_ids' => [], 'dates' => []])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['course_ids', 'dates']);
    }
}
