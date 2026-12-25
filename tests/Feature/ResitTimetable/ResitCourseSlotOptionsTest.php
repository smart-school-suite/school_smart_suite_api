<?php

namespace Tests\Feature\ResitTimetable;

use App\Models\Teacher;
use App\Services\ResitTimetable\ResitCourseSlotOptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The times offered for a requested resit are checked as resit generation
 * places them: each course counts only the students resitting it, and two
 * resits sharing a candidate never overlap.
 */
class ResitCourseSlotOptionsTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2099-12-07';

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('school_academic_years')->insert(['id' => 'year', 'specialty_id' => 'spec', 'school_branch_id' => 'b', 'system_academic_year_id' => 'sys', 'start_date' => '2099-01-01', 'end_date' => '2099-12-31']);
        DB::table('specialties')->insert(['id' => 'spec', 'specialty_name' => 'Software', 'school_branch_id' => 'b', 'level_id' => 'l', 'department_id' => 'd', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active']);
        DB::table('exams')->insert(['id' => 'exam', 'school_branch_id' => 'b', 'exam_type_id' => 't', 'school_year_id' => 'year', 'start_date' => '2099-12-01', 'end_date' => '2099-12-05']);
        DB::table('resit_exams')->insert(['id' => 'resit', 'school_branch_id' => 'b', 'exam_type_id' => 'rt', 'school_year_id' => 'year', 'start_date' => self::DAY, 'end_date' => '2099-12-08']);
        DB::table('resit_exam_references')->insert(['id' => 'ref', 'school_branch_id' => 'b', 'exam_id' => 'exam', 'resit_exam_id' => 'resit']);
        foreach (['algo' => 'Algorithms', 'db' => 'Databases', 'net' => 'Networks'] as $id => $title) {
            DB::table('courses')->insert(['id' => $id, 'course_code' => strtoupper($id), 'course_title' => $title, 'credit' => 3, 'school_branch_id' => 'b', 'semester_id' => 'sem']);
        }

        // 25 students resit Algorithms; s1 also resits Databases; s30 alone resits Networks.
        $resits = [];
        foreach (range(1, 25) as $i) {
            $resits[] = ["s{$i}", 'algo'];
        }
        $resits[] = ['s1', 'db'];
        $resits[] = ['s30', 'net'];
        foreach ($resits as [$student, $course]) {
            DB::table('student_resits')->insert(['id' => (string) Str::uuid(), 'school_branch_id' => 'b', 'student_id' => $student, 'course_id' => $course, 'exam_id' => 'exam']);
        }

        DB::table('hall_types')->insert(['id' => 'ht', 'name' => 'Exam', 'key' => 'exam.hall']);
        foreach (['h1' => ['Main Hall', 20], 'h2' => ['Annex', 10], 'h3' => ['Great Hall', 30]] as $id => [$name, $capacity]) {
            DB::table('halls')->insert(['id' => $id, 'name' => $name, 'capacity' => $capacity, 'status' => 'available', 'school_branch_id' => 'b']);
            DB::table('school_hall_types')->insert(['id' => "sht-{$id}", 'hall_id' => $id, 'hall_type_id' => 'ht', 'school_branch_id' => 'b']);
        }

        foreach (['t1' => 'Ada', 't2' => 'Ben'] as $id => $name) {
            DB::table('teachers')->insert(['id' => $id, 'name' => $name, 'first_name' => $name, 'last_name' => 'T', 'password' => 'x', 'username' => $id, 'email' => "{$id}@example.test", 'gender_id' => 'g', 'school_branch_id' => 'b']);
            DB::table('resit_invigilators')->insert(['id' => "inv-{$id}", 'school_branch_id' => 'b', 'resit_exam_id' => 'resit', 'actorable_id' => $id, 'actorable_type' => Teacher::class]);
        }
        // Ada teaches Algorithms, so she never invigilates its resit.
        DB::table('teacher_course_preferences')->insert(['id' => 'p', 'teacher_id' => 't1', 'course_id' => 'algo', 'school_branch_id' => 'b']);
    }

    private function slotOptions(array $courses, array $extra = []): array
    {
        return app(ResitCourseSlotOptionService::class)->options((object) ['id' => 'b'], 'resit', [
            'operational_period' => ['start_time' => '08:00', 'end_time' => '12:00'],
            'session_duration' => ['duration' => 120],
            ...$extra,
            'course_ids' => $courses,
            'dates' => [self::DAY],
        ]);
    }

    private function option(array $result, string $course, string $start): array
    {
        $entry = collect($result['courses'])->firstWhere('course_id', $course);
        return collect($entry['dates'][0]['options'])->firstWhere('start_time', $start);
    }

    public function test_each_course_counts_only_its_own_candidates(): void
    {
        $result = $this->slotOptions(['algo', 'net']);

        $this->assertSame(25, collect($result['courses'])->firstWhere('course_id', 'algo')['candidate_count']);
        $this->assertSame(1, collect($result['courses'])->firstWhere('course_id', 'net')['candidate_count']);

        $algo = $this->option($result, 'algo', '08:00');
        $this->assertTrue($algo['available']);
        // 25 resit Algorithms: the Great Hall alone, then the Main Hall with the Annex.
        $this->assertSame([['h3'], ['h1', 'h2']], array_column($algo['hall_groups'], 'hall_ids'));
        $this->assertSame(['inv-t2'], $algo['free_invigilator_ids']);
    }

    public function test_a_resit_sharing_a_candidate_is_kept_apart(): void
    {
        $result = $this->slotOptions(['db'], [
            'course_requested_slot' => [['course_id' => 'algo', 'date' => self::DAY, 'start_time' => '08:00', 'end_time' => '10:00']],
        ]);

        // s1 resits both, so Databases can't start at 09:00; Networks shares nobody.
        $this->assertFalse($this->option($result, 'db', '09:00')['available']);
        $this->assertTrue($this->option($result, 'db', '10:00')['available']);
        $net = $this->slotOptions(['net'], [
            'course_requested_slot' => [['course_id' => 'algo', 'date' => self::DAY, 'start_time' => '08:00', 'end_time' => '10:00']],
        ]);
        $this->assertTrue($this->option($net, 'net', '09:00')['available']);
    }

    public function test_the_endpoint_requires_courses_and_dates(): void
    {
        $this->withoutMiddleware();

        $this->postJson('/api/v1/resit-timetable-generation/resit-exam/resit/course-slot-options', [
            'operational_period' => ['start_time' => '08:00', 'end_time' => '12:00'],
            'session_duration' => ['duration' => 120],
            'course_ids' => [],
            'dates' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['course_ids', 'dates']);
    }
}
