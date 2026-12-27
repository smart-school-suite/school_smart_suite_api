<?php

namespace Tests\Feature\ResitTimetable;

use App\Exceptions\AppException;
use App\Services\ResitTimetable\ResitCandidateOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A resit exam's students are put in one order; each paper's halls take the
 * students resitting its course, in that order.
 */
class ResitCandidateOrderTest extends TestCase
{
    use RefreshDatabase;

    private object $school;
    private ResitCandidateOrderService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->school = (object) ['id' => 'b'];
        $this->service = app(ResitCandidateOrderService::class);

        DB::table('exam_types')->insert(['id' => 'rt', 'exam_name' => 'First Semester Resit', 'semester' => 'first', 'type' => 'resit', 'program_name' => 'HND', 'semester_id' => 'sem-1']);
        DB::table('exams')->insert(['id' => 'exam', 'school_branch_id' => 'b', 'exam_type_id' => 'rt', 'school_year_id' => 'sy', 'start_date' => '2099-12-01', 'end_date' => '2099-12-05']);
        DB::table('resit_exams')->insert(['id' => 'resit', 'school_branch_id' => 'b', 'exam_type_id' => 'rt', 'school_year_id' => 'sy', 'start_date' => '2099-12-07', 'end_date' => '2099-12-08']);
        DB::table('resit_exam_references')->insert(['id' => 'ref', 'school_branch_id' => 'b', 'exam_id' => 'exam', 'resit_exam_id' => 'resit']);
        DB::table('halls')->insert([
            ['id' => 'hb', 'name' => 'Hall B', 'capacity' => 2, 'school_branch_id' => 'b'],
            ['id' => 'ha', 'name' => 'Hall A', 'capacity' => 2, 'school_branch_id' => 'b'],
        ]);
        foreach (['algo' => 'Algorithms', 'db' => 'Databases'] as $id => $title) {
            DB::table('courses')->insert(['id' => $id, 'course_code' => strtoupper($id), 'course_title' => $title, 'credit' => 3, 'school_branch_id' => 'b', 'semester_id' => 'sem-1']);
        }

        // Algorithms in Hall A (2) and Hall B (2); Databases in Hall A (2) only.
        $this->paper('p-algo', 'algo', '2099-12-07', ['ha' => 2, 'hb' => 2]);
        $this->paper('p-db', 'db', '2099-12-08', ['ha' => 2]);

        // Five resit Algorithms; Abanda and Zang also resit Databases, and so does Bello.
        foreach (['Ngono Paul', 'Abanda Marie', 'Tchami Eric', 'Zang Luc', 'Mbarga Rose'] as $i => $name) {
            $this->student("s{$i}", $name);
            $this->resit("s{$i}", 'algo');
        }
        $this->student('s5', 'Bello Ali');
        foreach (['s1', 's3', 's5'] as $id) {
            $this->resit($id, 'db');
        }
    }

    private function paper(string $id, string $course, string $date, array $halls): void
    {
        DB::table('resit_exam_timetable_slots')->insert(['id' => $id, 'school_branch_id' => 'b', 'resit_exam_id' => 'resit', 'course_id' => $course, 'date' => $date, 'start_time' => '08:00:00', 'end_time' => '10:00:00', 'duration' => '120', 'specialty_id' => 'swe', 'level_id' => 'l', 'version_id' => 'v']);
        foreach ($halls as $hall => $count) {
            DB::table('resit_session_halls')->insert(['id' => "{$id}-{$hall}", 'candidate_count' => $count, 'resit_slot_id' => $id, 'hall_id' => $hall, 'school_branch_id' => 'b']);
        }
    }

    private function student(string $id, string $name): void
    {
        [$last, $first] = explode(' ', $name);
        DB::table('students')->insert(['id' => $id, 'name' => "{$first} {$last}", 'first_name' => $first, 'last_name' => $last, 'email' => "{$id}@example.test", 'password' => 'x', 'username' => $id, 'school_branch_id' => 'b', 'specialty_id' => 'swe', 'guardian_id' => 'g', 'student_batch_id' => 'sb', 'gender_id' => 'g', 'relationship_id' => 'r', 'student_source_id' => 's']);
    }

    private function resit(string $student, string $course): void
    {
        DB::table('student_resits')->insert(['id' => (string) Str::uuid(), 'school_branch_id' => 'b', 'student_id' => $student, 'course_id' => $course, 'exam_id' => 'exam']);
    }

    private function names(array $people): array
    {
        return array_column($people, 'name');
    }

    public function test_resit_exams_list_those_with_a_timetable_counting_each_student_once(): void
    {
        $exams = $this->service->resitExams($this->school);

        $this->assertSame(['resit'], array_column($exams, 'resit_exam_id'));
        $this->assertSame(6, $exams[0]['candidate_count']);
        $this->assertSame(2, $exams[0]['paper_count']);
        $this->assertSame(4, $exams[0]['seat_count']);
        $this->assertSame('not_configured', $exams[0]['order']['status']);
    }

    public function test_each_paper_seats_only_its_own_students_in_the_order(): void
    {
        $result = $this->service->configure($this->school, 'resit', 'alphabetical');
        [$algo, $db] = $result['papers'];

        $this->assertSame('configured', $result['order']['status']);
        $this->assertSame(['Hall A', 'Hall B'], array_column($algo['halls'], 'hall_name'));
        // Bello resits only Databases, so Algorithms starts with Abanda.
        $this->assertSame(['Marie Abanda', 'Rose Mbarga'], $this->names($algo['halls'][0]['candidates']));
        $this->assertSame(['Paul Ngono', 'Eric Tchami'], $this->names($algo['halls'][1]['candidates']));
        $this->assertSame(['Luc Zang'], $this->names($algo['unplaced']));
        $this->assertSame(5, $algo['candidate_count']);

        // Positions count within the paper.
        $this->assertSame([1, 2], array_column($db['halls'][0]['candidates'], 'position'));
        $this->assertSame(['Marie Abanda', 'Ali Bello'], $this->names($db['halls'][0]['candidates']));
        $this->assertSame(['Luc Zang'], $this->names($db['unplaced']));
    }

    public function test_sheets_list_each_resit_sitting_by_hall_without_seat_numbers(): void
    {
        $this->service->configure($this->school, 'resit', 'alphabetical');
        $sheets = $this->service->sheets($this->school, ['resit']);

        $this->assertSame(['resit'], array_column($sheets['exams'], 'exam_id'));
        $this->assertNotEmpty($sheets['sittings']);
        foreach ($sheets['sittings'] as $sitting) {
            foreach ($sitting['halls'] as $hall) {
                $candidates = collect($hall['groups'])->flatMap(fn ($group) => $group['candidates']);
                $this->assertSame($candidates->count(), $hall['candidate_count'], "{$sitting['key']} {$hall['hall_name']}");
                $this->assertLessThanOrEqual($hall['seats'], $hall['candidate_count']);
                $this->assertFalse($candidates->contains(fn ($candidate) => array_key_exists('seat', $candidate)));
            }
        }
        // Algorithms' first hall: its own students, first in the order.
        $algoHallA = collect($sheets['sittings'])->flatMap(fn ($s) => $s['halls'])
            ->first(fn ($hall) => $hall['hall_name'] === 'Hall A' && $hall['groups'][0]['course_title'] === $this->courseTitle('algo'));
        $this->assertSame(['Marie Abanda', 'Rose Mbarga'], $this->names($algoHallA['groups'][0]['candidates']));
    }

    private function courseTitle(string $id): string
    {
        return DB::table('courses')->where('id', $id)->value('course_title');
    }

    public function test_a_new_resit_student_makes_the_order_out_of_date_until_configured_again(): void
    {
        $this->service->configure($this->school, 'resit', 'random');
        $this->student('late', 'Aba Ada');
        $this->resit('late', 'db');

        $show = $this->service->show($this->school, 'resit');
        $this->assertSame('outdated', $show['order']['status']);
        $this->assertSame(1, $show['order']['added_since']);
        $this->assertSame(['Ada Aba'], $this->names($show['unordered']));

        $again = $this->service->configure($this->school, 'resit', 'alphabetical');
        $this->assertSame('configured', $again['order']['status']);
        $this->assertSame('Ada Aba', $again['papers'][1]['halls'][0]['candidates'][0]['name']);
    }

    public function test_reset_removes_the_order(): void
    {
        $this->service->configure($this->school, 'resit', 'alphabetical');
        $this->service->reset($this->school, 'resit');

        $show = $this->service->show($this->school, 'resit');
        $this->assertSame('not_configured', $show['order']['status']);
        $this->assertSame([], $show['papers'][0]['halls'][0]['candidates']);
        $this->assertSame(2, $show['papers'][0]['halls'][0]['seats']);
    }

    public function test_a_resit_exam_without_a_timetable_cannot_be_configured(): void
    {
        DB::table('resit_exams')->insert(['id' => 'other', 'school_branch_id' => 'b', 'exam_type_id' => 'rt', 'school_year_id' => 'sy', 'start_date' => '2099-12-07', 'end_date' => '2099-12-08']);

        $this->expectException(AppException::class);
        $this->service->configure($this->school, 'other', 'alphabetical');
    }

    public function test_the_endpoint_validates_the_method(): void
    {
        $this->withoutMiddleware();

        $this->postJson('/api/v1/resit-timetable-generation/candidate-order/resit-exam/resit', ['method' => 'by_height'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['method']);
    }
}
