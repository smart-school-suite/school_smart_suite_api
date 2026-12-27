<?php

namespace Tests\Feature\ExamTimetable;

use App\Exceptions\AppException;
use App\Services\ExamTimetable\ExamCandidateOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** An exam's candidates are put in one order and fill each paper's halls in it. */
class ExamCandidateOrderTest extends TestCase
{
    use RefreshDatabase;

    private object $school;
    private ExamCandidateOrderService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->school = (object) ['id' => 'b'];
        $this->service = app(ExamCandidateOrderService::class);

        DB::table('exam_types')->insert(['id' => 'final', 'exam_name' => 'Final', 'semester' => 'first', 'type' => 'exam', 'program_name' => 'HND', 'semester_id' => 'sem-1']);
        DB::table('exams')->insert(['id' => 'exam', 'school_branch_id' => 'b', 'exam_type_id' => 'final', 'school_year_id' => 'sy', 'start_date' => '2099-12-07', 'end_date' => '2099-12-11']);
        DB::table('halls')->insert([
            ['id' => 'hb', 'name' => 'Hall B', 'capacity' => 2, 'school_branch_id' => 'b'],
            ['id' => 'ha', 'name' => 'Hall A', 'capacity' => 3, 'school_branch_id' => 'b'],
        ]);
        DB::table('courses')->insert(['id' => 'algo', 'course_code' => 'A1', 'course_title' => 'Algorithms', 'credit' => 3, 'school_branch_id' => 'b', 'semester_id' => 'sem-1']);
        DB::table('exam_timetable_slots')->insert(['id' => 'slot', 'date' => '2099-12-07', 'start_time' => '08:00:00', 'end_time' => '10:00:00', 'course_id' => 'algo', 'version_id' => 'v', 'exam_id' => 'exam', 'school_branch_id' => 'b']);
        DB::table('exam_session_halls')->insert([
            ['id' => 'sb', 'candidate_count' => 2, 'exam_slot_id' => 'slot', 'specialty_id' => 'swe', 'hall_id' => 'hb', 'school_branch_id' => 'b'],
            ['id' => 'sa', 'candidate_count' => 3, 'exam_slot_id' => 'slot', 'specialty_id' => 'swe', 'hall_id' => 'ha', 'school_branch_id' => 'b'],
        ]);
        foreach (['Ngono Paul', 'Abanda Marie', 'Tchami Eric', 'Bello Ali', 'Mbarga Rose', 'Zang Luc'] as $i => $name) {
            [$last, $first] = explode(' ', $name);
            $this->candidate("s{$i}", $first, $last);
        }
    }

    private function candidate(string $id, string $first, string $last): void
    {
        DB::table('students')->insert(['id' => $id, 'name' => "{$first} {$last}", 'first_name' => $first, 'last_name' => $last, 'email' => "{$id}@example.test", 'password' => 'x', 'username' => $id, 'school_branch_id' => 'b', 'specialty_id' => 'swe', 'guardian_id' => 'g', 'student_batch_id' => 'sb', 'gender_id' => 'g', 'relationship_id' => 'r', 'student_source_id' => 's']);
        DB::table('exam_candidates')->insert(['id' => "c-{$id}", 'student_id' => $id, 'exam_id' => 'exam', 'school_branch_id' => 'b']);
    }

    private function names(array $people): array
    {
        return array_column($people, 'name');
    }

    public function test_exams_list_only_exams_with_a_timetable_and_starts_not_configured(): void
    {
        DB::table('exams')->insert(['id' => 'other', 'school_branch_id' => 'b', 'exam_type_id' => 'final', 'school_year_id' => 'sy', 'start_date' => '2099-12-07', 'end_date' => '2099-12-11']);

        $exams = $this->service->exams($this->school);

        $this->assertSame(['exam'], array_column($exams, 'exam_id'));
        $this->assertSame(6, $exams[0]['candidate_count']);
        $this->assertSame(5, $exams[0]['seat_count']);
        $this->assertSame(2, $exams[0]['hall_count']);
        $this->assertSame('not_configured', $exams[0]['order']['status']);
    }

    public function test_alphabetical_order_fills_halls_by_name_and_leaves_the_rest_unplaced(): void
    {
        $result = $this->service->configure($this->school, 'exam', 'alphabetical');

        $this->assertSame('configured', $result['order']['status']);
        $paper = $result['papers'][0];
        $this->assertSame(['Hall A', 'Hall B'], array_column($paper['halls'], 'hall_name'));
        $this->assertSame(['Marie Abanda', 'Ali Bello', 'Rose Mbarga'], $this->names($paper['halls'][0]['candidates']));
        $this->assertSame(['Paul Ngono', 'Eric Tchami'], $this->names($paper['halls'][1]['candidates']));
        $this->assertSame([4, 5], array_column($paper['halls'][1]['candidates'], 'position'));
        // Six candidates, five seats: the last one is not placed.
        $this->assertSame(['Luc Zang'], $this->names($paper['unplaced']));
    }

    public function test_random_order_places_every_candidate_once(): void
    {
        $paper = $this->service->configure($this->school, 'exam', 'random')['papers'][0];

        $seated = [...$this->names($paper['halls'][0]['candidates']), ...$this->names($paper['halls'][1]['candidates']), ...$this->names($paper['unplaced'])];
        sort($seated);
        $this->assertSame(['Ali Bello', 'Eric Tchami', 'Luc Zang', 'Marie Abanda', 'Paul Ngono', 'Rose Mbarga'], $seated);
        $this->assertSame('random', $this->service->show($this->school, 'exam')['order']['method']);
    }

    public function test_a_candidate_added_later_makes_the_order_out_of_date_until_configured_again(): void
    {
        $this->service->configure($this->school, 'exam', 'alphabetical');
        $this->candidate('late', 'Ada', 'Aba');

        $show = $this->service->show($this->school, 'exam');
        $this->assertSame('outdated', $show['order']['status']);
        $this->assertSame(1, $show['order']['added_since']);
        $this->assertSame(['Ada Aba'], $this->names($show['unordered']));

        $again = $this->service->configure($this->school, 'exam', 'alphabetical');
        $this->assertSame('configured', $again['order']['status']);
        $this->assertSame('Ada Aba', $again['papers'][0]['halls'][0]['candidates'][0]['name']);
    }

    public function test_reset_removes_the_order(): void
    {
        $this->service->configure($this->school, 'exam', 'alphabetical');
        $this->service->reset($this->school, 'exam');

        $show = $this->service->show($this->school, 'exam');
        $this->assertSame('not_configured', $show['order']['status']);
        $this->assertSame([], $show['papers'][0]['halls'][0]['candidates']);
        $this->assertSame(3, $show['papers'][0]['halls'][0]['seats']);
    }

    public function test_sheets_merge_a_hall_two_exams_share_at_the_same_time_and_give_halls_not_seats(): void
    {
        // A second specialty sits the same exam type at the same time, partly in Hall A.
        DB::table('exams')->insert(['id' => 'exam2', 'school_branch_id' => 'b', 'exam_type_id' => 'final', 'school_year_id' => 'sy2', 'start_date' => '2099-12-07', 'end_date' => '2099-12-11']);
        DB::table('courses')->insert(['id' => 'net', 'course_code' => 'N1', 'course_title' => 'Networks', 'credit' => 3, 'school_branch_id' => 'b', 'semester_id' => 'sem-1']);
        DB::table('exam_timetable_slots')->insert(['id' => 'slot2', 'date' => '2099-12-07', 'start_time' => '08:00:00', 'end_time' => '10:00:00', 'course_id' => 'net', 'version_id' => 'v2', 'exam_id' => 'exam2', 'school_branch_id' => 'b']);
        DB::table('exam_session_halls')->insert(['id' => 's2a', 'candidate_count' => 2, 'exam_slot_id' => 'slot2', 'specialty_id' => 'net', 'hall_id' => 'ha', 'school_branch_id' => 'b']);
        foreach (['x1' => ['Yves', 'Atangana'], 'x2' => ['Joy', 'Ewane']] as $id => [$first, $last]) {
            DB::table('students')->insert(['id' => $id, 'name' => "{$first} {$last}", 'first_name' => $first, 'last_name' => $last, 'email' => "{$id}@example.test", 'password' => 'x', 'username' => $id, 'school_branch_id' => 'b', 'specialty_id' => 'net', 'guardian_id' => 'g', 'student_batch_id' => 'sb', 'gender_id' => 'g', 'relationship_id' => 'r', 'student_source_id' => 's']);
            DB::table('exam_candidates')->insert(['id' => "c-{$id}", 'student_id' => $id, 'exam_id' => 'exam2', 'school_branch_id' => 'b']);
        }
        $this->service->configure($this->school, 'exam', 'alphabetical');

        // Before exam2 is ordered its hall share has no names, and it says so.
        $before = $this->service->sheets($this->school, ['exam', 'exam2']);
        $this->assertSame(['configured', 'not_configured'], array_map(fn ($id) => collect($before['exams'])->firstWhere('exam_id', $id)['order']['status'], ['exam', 'exam2']));

        $this->service->configure($this->school, 'exam2', 'alphabetical');
        $sheets = $this->service->sheets($this->school, ['exam', 'exam2']);

        $this->assertCount(1, $sheets['sittings']);
        $sitting = $sheets['sittings'][0];
        $this->assertSame(['2099-12-07', '08:00', '10:00'], [$sitting['date'], $sitting['start_time'], $sitting['end_time']]);
        $this->assertSame(['Hall A', 'Hall B'], array_column($sitting['halls'], 'hall_name'));

        // Hall A is one list: both exams' groups, up to its capacity of 5.
        $hallA = $sitting['halls'][0];
        $this->assertSame(5, $hallA['seats']);
        $this->assertSame(5, $hallA['candidate_count']);
        $this->assertSame(['Algorithms', 'Networks'], array_column($hallA['groups'], 'course_title'));
        $this->assertSame(['Marie Abanda', 'Ali Bello', 'Rose Mbarga'], array_column($hallA['groups'][0]['candidates'], 'name'));
        // Halls, not seats: invigilators seat the candidates, so no seat numbers are given.
        $candidates = collect($sitting['halls'])->flatMap(fn ($hall) => $hall['groups'])->flatMap(fn ($group) => $group['candidates']);
        $this->assertFalse($candidates->contains(fn ($candidate) => array_key_exists('seat', $candidate)));
        $this->assertArrayNotHasKey('first_seat', $hallA['groups'][0]);
        $this->assertSame(['Yves Atangana', 'Joy Ewane'], array_column($hallA['groups'][1]['candidates'], 'name'));

        // Hall B holds only the first exam: the next two in its order.
        $this->assertSame(['Paul Ngono', 'Eric Tchami'], array_column($sitting['halls'][1]['groups'][0]['candidates'], 'name'));
        // The first exam's sixth candidate has no hall (the halls are full), and the sheet says so.
        $this->assertSame([['exam', 1]], array_map(fn ($u) => [$u['exam_id'], $u['count']], $sitting['unplaced']));
    }

    public function test_sheets_need_at_least_one_exam(): void
    {
        $this->expectException(AppException::class);
        $this->service->sheets($this->school, []);
    }

    public function test_an_exam_without_a_timetable_cannot_be_configured(): void
    {
        DB::table('exams')->insert(['id' => 'other', 'school_branch_id' => 'b', 'exam_type_id' => 'final', 'school_year_id' => 'sy', 'start_date' => '2099-12-07', 'end_date' => '2099-12-11']);

        $this->expectException(AppException::class);
        $this->service->configure($this->school, 'other', 'alphabetical');
    }
}
