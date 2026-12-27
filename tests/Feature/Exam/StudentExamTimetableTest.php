<?php

namespace Tests\Feature\Exam;

use App\Models\Student;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * GET exam-timetable/student/{id}/exam/{examId}/timetable,
 * GET exam-timetable/student/{id}/current and
 * GET exam/student/{id}/exam/{examId}/form-b: a student's exam timetables
 * and the Form B the app turns into a PDF.
 */
class StudentExamTimetableTest extends TestCase
{
    use \Tests\Concerns\ActivatesStudents;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-09 09:00:00');

        DB::table('schools')->insert(['id' => 'school-1', 'name' => 'Bright Future University', 'type' => 'university', 'country_id' => 'cm']);
        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main Campus', 'abbreviation' => 'MC', 'address' => 'Molyko', 'city' => 'Buea']);
        DB::table('levels')->insert(['id' => 'lvl-2', 'name' => 'Level 200', 'level' => 200, 'program_name' => 'l2', 'level_type_id' => 't']);
        DB::table('departments')->insert(['id' => 'computing', 'department_name' => 'Computing', 'school_branch_id' => 'branch-1']);
        DB::table('genders')->insert(['id' => 'female', 'name' => 'Female']);
        DB::table('student_batches')->insert(['id' => 'batch-1', 'name' => 'Batch 2025', 'description' => '-', 'school_branch_id' => 'branch-1']);
        DB::table('system_academic_years')->insert(['id' => 'sys-26', 'name' => '2026/2027', 'year_start' => 2026, 'year_end' => 2027]);
        DB::table('semesters')->insert(['id' => 'first', 'name' => 'First Semester', 'count' => 1, 'program_name' => 's1']);
        DB::table('exam_types')->insert(['id' => 'exam-1', 'exam_name' => 'First Semester Exam', 'semester' => 'first', 'type' => 'exam', 'program_name' => 'e1', 'semester_id' => 'first']);

        foreach (['swe' => 'Software Engineering', 'acc' => 'Accounting'] as $id => $name) {
            DB::table('specialties')->insert(['id' => $id, 'specialty_name' => $name, 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'computing', 'level_id' => 'lvl-2']);
            DB::table('school_academic_years')->insert(['id' => "sy-$id", 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'specialty_id' => $id, 'system_academic_year_id' => 'sys-26', 'school_branch_id' => 'branch-1']);
        }

        $this->student('stu-1', 'swe');
        $this->student('stu-2', 'acc');

        // Two exams with timetables for the student's year (one over, one
        // coming), and one for another specialty.
        $this->exam('exam-old', 'sy-swe', '2026-11-02', '2026-11-03');
        $this->exam('exam-now', 'sy-swe', '2026-12-14', '2026-12-16');
        $this->exam('exam-acc', 'sy-acc', '2026-12-14', '2026-12-16');

        foreach ([['swe201', 'SWE201', 'Data Structures', 4], ['swe203', 'SWE203', 'Algorithms', 3], ['gen201', 'GEN201', 'French', 2]] as [$id, $code, $title, $credit]) {
            DB::table('courses')->insert(['id' => $id, 'course_code' => $code, 'course_title' => $title, 'credit' => $credit, 'semester_id' => 'first', 'school_branch_id' => 'branch-1', 'status' => 'active']);
            DB::table('course_specialties')->insert(['id' => "cs-$id", 'course_id' => $id, 'specialty_id' => 'swe', 'school_branch_id' => 'branch-1']);
        }
        DB::table('courses')->insert(['id' => 'acc201', 'course_code' => 'ACC201', 'course_title' => 'Ledgers', 'credit' => 3, 'semester_id' => 'first', 'school_branch_id' => 'branch-1', 'status' => 'active']);
        DB::table('course_specialties')->insert(['id' => 'cs-acc201', 'course_id' => 'acc201', 'specialty_id' => 'acc', 'school_branch_id' => 'branch-1']);

        $this->slot('old-1', 'exam-old', 'swe201', '2026-11-02', '08:00', '10:00');
        // Stored out of order: the API sorts by date and time.
        $this->slot('now-2', 'exam-now', 'swe203', '2026-12-16', '13:00', '15:00');
        $this->slot('now-1', 'exam-now', 'swe201', '2026-12-14', '08:00:00', '11:00:00');
        $this->slot('acc-1', 'exam-acc', 'acc201', '2026-12-14', '08:00', '10:00');

        // The first paper sits two specialties: the student's hall is theirs.
        DB::table('halls')->insert([
            ['id' => 'hall-a', 'name' => 'Amphi 300', 'capacity' => 300, 'school_branch_id' => 'branch-1'],
            ['id' => 'hall-b', 'name' => 'Hall B', 'capacity' => 80, 'school_branch_id' => 'branch-1'],
        ]);
        DB::table('exam_session_halls')->insert([
            ['id' => 'sh-1', 'exam_slot_id' => 'now-1', 'hall_id' => 'hall-a', 'specialty_id' => 'swe', 'candidate_count' => 40, 'school_branch_id' => 'branch-1'],
            ['id' => 'sh-2', 'exam_slot_id' => 'now-1', 'hall_id' => 'hall-b', 'specialty_id' => 'acc', 'candidate_count' => 30, 'school_branch_id' => 'branch-1'],
        ]);
        DB::table('teachers')->insert(['id' => 'tea-1', 'name' => 'Dr. Ada Lovelace', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'password' => 'x', 'username' => 'ada', 'email' => 'ada@example.test', 'gender_id' => 'female', 'school_branch_id' => 'branch-1']);
        DB::table('exam_invigilators')->insert(['id' => 'inv-1', 'exam_id' => 'exam-now', 'actorable_id' => 'tea-1', 'actorable_type' => \App\Models\Teacher::class, 'school_branch_id' => 'branch-1']);
        DB::table('exam_session_invigs')->insert(['id' => 'si-1', 'exam_slot_id' => 'now-1', 'exam_session_hall_id' => 'sh-1', 'invigilator_id' => 'inv-1', 'school_branch_id' => 'branch-1']);

        $this->activateStudents();
    }

    private function student(string $id, string $specialty): void
    {
        DB::table('students')->insert(['id' => $id, 'name' => 'Jane Doe', 'first_name' => 'Jane', 'last_name' => 'Doe', 'email' => "$id@example.com", 'phone' => "+23767712345{$id[4]}", 'DOB' => '2004-05-17', 'password' => 'x', 'username' => $id, 'school_branch_id' => 'branch-1', 'specialty_id' => $specialty, 'school_academic_year_id' => "sy-$specialty", 'guardian_id' => 'g', 'student_batch_id' => 'batch-1', 'gender_id' => 'female', 'relationship_id' => 'r', 'student_source_id' => 's']);
    }

    private function exam(string $id, string $year, string $start, string $end): void
    {
        DB::table('exams')->insert(['id' => $id, 'school_branch_id' => 'branch-1', 'exam_type_id' => 'exam-1', 'school_year_id' => $year, 'max_score' => 70, 'start_date' => $start, 'end_date' => $end]);
    }

    private function slot(string $id, string $exam, string $course, string $date, string $start, string $end): void
    {
        DB::table('exam_timetable_slots')->insert(['id' => $id, 'date' => $date, 'start_time' => $start, 'end_time' => $end, 'exam_id' => $exam, 'course_id' => $course, 'version_id' => "v-$exam", 'school_branch_id' => 'branch-1']);
    }

    private function as(string $id): static
    {
        Sanctum::actingAs(Student::find($id));

        return $this;
    }

    public function test_a_student_gets_an_exam_timetable_in_order_with_their_hall(): void
    {
        $data = $this->as('stu-1')->getJson('/api/v1/exam-timetable/student/stu-1/exam/exam-now/timetable')
            ->assertOk()
            ->json('data');

        $this->assertSame('exam-now', $data['exam']['exam_id']);
        $this->assertSame('First Semester Exam', $data['exam']['exam_name']);
        $this->assertSame('First Semester', $data['exam']['semester']);
        $this->assertSame('Software Engineering', $data['exam']['specialty_name']);
        $this->assertSame('2026/2027', $data['exam']['academic_year']);

        $this->assertSame(['now-1', 'now-2'], array_column($data['slots'], 'id'));
        $first = $data['slots'][0];
        $this->assertSame(['Data Structures', 'SWE201', 4], [$first['course_title'], $first['course_code'], $first['course_credit']]);
        $this->assertSame(['2026-12-14', '08:00', '11:00'], [$first['date'], $first['start_time'], $first['end_time']]);
        $this->assertSame(['Amphi 300'], $first['halls']);
        $this->assertSame([['id' => 'tea-1', 'name' => 'Dr. Ada Lovelace']], $first['invigilators']);
        $this->assertSame([], $data['slots'][1]['halls']);
    }

    public function test_home_gets_the_exam_under_way_or_next(): void
    {
        $this->as('stu-1');

        // Before the exam: the next one (the November exam is over).
        $this->getJson('/api/v1/exam-timetable/student/stu-1/current')
            ->assertOk()
            ->assertJsonPath('data.exam.exam_id', 'exam-now')
            ->assertJsonCount(2, 'data.slots');

        // During its last paper it is still current; once that ends, nothing is.
        Carbon::setTestNow('2026-12-16 14:59:00');
        $this->getJson('/api/v1/exam-timetable/student/stu-1/current')->assertJsonPath('data.exam.exam_id', 'exam-now');
        Carbon::setTestNow('2026-12-16 15:00:00');
        $this->getJson('/api/v1/exam-timetable/student/stu-1/current')->assertOk()->assertJsonPath('data', null);
    }

    public function test_form_b_has_the_student_and_the_courses_they_write(): void
    {
        $data = $this->as('stu-1')->getJson('/api/v1/exam/student/stu-1/exam/exam-now/form-b')
            ->assertOk()
            ->json('data');

        $this->assertSame('Jane Doe', $data['student']['name']);
        $this->assertSame('Software Engineering', $data['student']['specialty']);
        $this->assertSame('Level 200', $data['student']['level']);
        $this->assertSame('Computing', $data['student']['department']);
        $this->assertSame('Female', $data['student']['gender']);
        $this->assertSame('2004-05-17', $data['student']['date_of_birth']);
        $this->assertSame('2026/2027', $data['student']['academic_year']);
        $this->assertArrayNotHasKey('avatar', $data['student']);
        $this->assertSame('Bright Future University', $data['school']['name']);
        $this->assertSame('Molyko, Buea', $data['school']['address']);
        $this->assertSame('First Semester Exam', $data['exam']['exam_name']);

        // Every course of the exam, by code; another specialty's are not.
        $this->assertSame(['GEN201', 'SWE201', 'SWE203'], array_column($data['courses'], 'course_code'));
        $this->assertSame(['French', 'Data Structures', 'Algorithms'], array_column($data['courses'], 'course_title'));
        $this->assertSame([2, 4, 3], array_column($data['courses'], 'course_credit'));
        $this->assertSame(9, $data['total_credit']);
        // With the timetable out, each course says when it is written.
        $this->assertSame(['2026-12-14', '08:00', '11:00'], [$data['courses'][1]['date'], $data['courses'][1]['start_time'], $data['courses'][1]['end_time']]);
        $this->assertNull($data['courses'][0]['date']);
    }

    /** A January resit of the December exam: stu-1 resits Data Structures only. */
    private function resit(): void
    {
        DB::table('exam_types')->insert(['id' => 'resit-1', 'exam_name' => 'First Semester Resit', 'semester' => 'first', 'type' => 'resit', 'program_name' => 'r1', 'semester_id' => 'first']);
        DB::table('resit_exams')->insert(['id' => 'resit-jan', 'school_branch_id' => 'branch-1', 'exam_type_id' => 'resit-1', 'school_year_id' => 'sy-swe', 'start_date' => '2027-01-11', 'end_date' => '2027-01-12']);
        DB::table('resit_exam_references')->insert(['id' => 'ref-1', 'school_branch_id' => 'branch-1', 'exam_id' => 'exam-now', 'resit_exam_id' => 'resit-jan']);
        DB::table('resit_candidates')->insert(['id' => 'rc-1', 'resit_exam_id' => 'resit-jan', 'student_id' => 'stu-1', 'school_branch_id' => 'branch-1']);
        DB::table('student_resits')->insert(['id' => 'sr-1', 'school_branch_id' => 'branch-1', 'student_id' => 'stu-1', 'course_id' => 'swe201', 'exam_id' => 'exam-now']);
        foreach ([['rs-2', 'swe203', '2027-01-12'], ['rs-1', 'swe201', '2027-01-11']] as [$id, $course, $date]) {
            DB::table('resit_exam_timetable_slots')->insert(['id' => $id, 'school_branch_id' => 'branch-1', 'resit_exam_id' => 'resit-jan', 'course_id' => $course, 'date' => $date, 'start_time' => '09:00', 'end_time' => '11:00', 'duration' => '2h', 'specialty_id' => 'swe', 'level_id' => 'lvl-2']);
        }
        DB::table('resit_session_halls')->insert(['id' => 'rsh-1', 'resit_slot_id' => 'rs-1', 'hall_id' => 'hall-b', 'candidate_count' => 12, 'school_branch_id' => 'branch-1']);
        DB::table('resit_invigilators')->insert(['id' => 'ri-1', 'resit_exam_id' => 'resit-jan', 'actorable_id' => 'tea-1', 'actorable_type' => \App\Models\Teacher::class, 'school_branch_id' => 'branch-1']);
        DB::table('resit_session_invigs')->insert(['id' => 'rsi-1', 'resit_slot_id' => 'rs-1', 'resit_session_hall_id' => 'rsh-1', 'invigilator_id' => 'ri-1', 'school_branch_id' => 'branch-1']);
    }

    public function test_a_student_gets_the_resit_papers_they_write(): void
    {
        $this->resit();
        $data = $this->as('stu-1')->getJson('/api/v1/exam-timetable/student/stu-1/resit/resit-jan/timetable')
            ->assertOk()
            ->json('data');

        $this->assertSame('resit-jan', $data['exam']['exam_id']);
        $this->assertSame('First Semester Resit', $data['exam']['exam_name']);
        $this->assertSame('resit', $data['exam']['exam_kind']);
        // Algorithms is on the resit timetable, but stu-1 does not resit it.
        $this->assertSame(['rs-1'], array_column($data['slots'], 'id'));
        $this->assertSame(['SWE201', '2027-01-11', '09:00', '11:00'], [$data['slots'][0]['course_code'], $data['slots'][0]['date'], $data['slots'][0]['start_time'], $data['slots'][0]['end_time']]);
        $this->assertSame(['Hall B'], $data['slots'][0]['halls']);
        $this->assertSame('Dr. Ada Lovelace', $data['slots'][0]['invigilators'][0]['name']);

        // Not a candidate: not theirs.
        $this->as('stu-2')->getJson('/api/v1/exam-timetable/student/stu-2/resit/resit-jan/timetable')->assertNotFound();
    }

    public function test_home_moves_on_to_the_resit_once_the_exam_is_over(): void
    {
        $this->resit();
        $this->as('stu-1');

        $this->getJson('/api/v1/exam-timetable/student/stu-1/current')->assertJsonPath('data.exam.exam_id', 'exam-now');
        Carbon::setTestNow('2026-12-20 09:00:00');
        $this->getJson('/api/v1/exam-timetable/student/stu-1/current')
            ->assertJsonPath('data.exam.exam_id', 'resit-jan')
            ->assertJsonPath('data.exam.exam_kind', 'resit')
            ->assertJsonCount(1, 'data.slots');
    }

    public function test_students_only_see_their_own_exams(): void
    {
        $this->as('stu-1');
        $this->getJson('/api/v1/exam-timetable/student/stu-2/current')->assertForbidden();
        $this->getJson('/api/v1/exam/student/stu-2/exam/exam-acc/form-b')->assertForbidden();
        $this->getJson('/api/v1/exam-timetable/student/stu-1/exam/exam-acc/timetable')->assertNotFound();
        $this->getJson('/api/v1/exam/student/stu-1/exam/exam-acc/form-b')->assertNotFound();
    }
}
