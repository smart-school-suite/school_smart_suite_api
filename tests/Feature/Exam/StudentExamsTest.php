<?php

namespace Tests\Feature\Exam;

use App\Exceptions\AppException;
use App\Services\Exam\ExamService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StudentExamsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-09 09:00:00');

        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('levels')->insert([
            ['id' => 'lvl-1', 'name' => 'Level 100', 'level' => 100, 'program_name' => 'l1', 'level_type_id' => 't'],
            ['id' => 'lvl-2', 'name' => 'Level 200', 'level' => 200, 'program_name' => 'l2', 'level_type_id' => 't'],
        ]);
        DB::table('system_academic_years')->insert([
            ['id' => 'sys-25', 'name' => '2025/2026', 'year_start' => 2025, 'year_end' => 2026],
            ['id' => 'sys-26', 'name' => '2026/2027', 'year_start' => 2026, 'year_end' => 2027],
        ]);
        DB::table('semesters')->insert([
            ['id' => 'first', 'name' => 'First Semester', 'count' => 1, 'program_name' => 's1'],
            ['id' => 'second', 'name' => 'Second Semester', 'count' => 2, 'program_name' => 's2'],
        ]);
        DB::table('exam_types')->insert([
            ['id' => 'ca-1', 'exam_name' => 'First CA', 'semester' => 'first', 'type' => 'ca', 'program_name' => 'ca1', 'semester_id' => 'first'],
            ['id' => 'exam-1', 'exam_name' => 'First Exam', 'semester' => 'first', 'type' => 'exam', 'program_name' => 'e1', 'semester_id' => 'first'],
            ['id' => 'exam-2', 'exam_name' => 'Second Exam', 'semester' => 'second', 'type' => 'exam', 'program_name' => 'e2', 'semester_id' => 'second'],
            ['id' => 'resit-1', 'exam_name' => 'First Resit', 'semester' => 'first', 'type' => 'resit', 'program_name' => 'r1', 'semester_id' => 'first'],
        ]);

        // Software Engineering: Level 100 last year, Level 200 this year.
        foreach (['swe-1' => 'lvl-1', 'swe-2' => 'lvl-2', 'acc' => 'lvl-2'] as $id => $level) {
            DB::table('specialties')->insert(['id' => $id, 'specialty_name' => $id === 'acc' ? 'Accounting' : 'Software Engineering', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'd', 'level_id' => $level]);
        }
        foreach (['sy-swe-1' => ['swe-1', 'sys-25'], 'sy-swe-2' => ['swe-2', 'sys-26'], 'sy-acc' => ['acc', 'sys-26']] as $id => [$specialty, $sys]) {
            DB::table('school_academic_years')->insert(['id' => $id, 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'specialty_id' => $specialty, 'system_academic_year_id' => $sys, 'school_branch_id' => 'branch-1']);
        }

        $this->student('stu-1', 'swe-2', 'sy-swe-2');

        // This year's exams for the student's year, one for another specialty.
        $this->exam('ca-now', 'ca-1', 'sy-swe-2', '2026-10-05', '2026-10-09');
        $this->exam('exam-now', 'exam-1', 'sy-swe-2', '2026-12-14', '2026-12-18');
        $this->exam('exam-2-now', 'exam-2', 'sy-swe-2', '2027-05-10', '2027-05-14');
        $this->exam('acc-exam', 'exam-1', 'sy-acc', '2026-12-14', '2026-12-18');
        // Last year's exam the student sat, and one they did not.
        $this->exam('exam-last', 'exam-1', 'sy-swe-1', '2025-12-14', '2025-12-18');
        $this->exam('exam-last-other', 'ca-1', 'sy-swe-1', '2025-10-05', '2025-10-09');
        DB::table('exam_candidates')->insert(['id' => 'cand-1', 'school_branch_id' => 'branch-1', 'exam_id' => 'exam-last', 'student_id' => 'stu-1']);

        // A resit the student registered for and one they did not.
        foreach (['resit-mine', 'resit-other'] as $id) {
            DB::table('resit_exams')->insert(['id' => $id, 'school_branch_id' => 'branch-1', 'exam_type_id' => 'resit-1', 'school_year_id' => 'sy-swe-2', 'start_date' => '2027-01-20', 'end_date' => '2027-01-22']);
        }
        DB::table('resit_candidates')->insert(['id' => 'rc-1', 'resit_exam_id' => 'resit-mine', 'student_id' => 'stu-1', 'school_branch_id' => 'branch-1']);

        DB::table('exam_result_publications')->insert([
            ['id' => 'pub-1', 'exam_id' => 'ca-now', 'school_branch_id' => 'branch-1', 'published_at' => '2026-10-20 08:00:00'],
            ['id' => 'pub-2', 'exam_id' => 'exam-now', 'school_branch_id' => 'branch-1', 'published_at' => '2027-01-10 08:00:00'],
        ]);
        DB::table('exam_timetable_slots')->insert(['id' => 'slot-1', 'date' => '2026-12-14', 'start_time' => '08:00', 'end_time' => '10:00', 'exam_id' => 'exam-now', 'course_id' => 'c', 'version_id' => 'v', 'school_branch_id' => 'branch-1']);
    }

    private function student(string $id, string $specialty, ?string $year): void
    {
        DB::table('students')->insert(['id' => $id, 'name' => $id, 'first_name' => $id, 'last_name' => 'L', 'email' => "$id@example.com", 'password' => 'x', 'username' => $id, 'school_branch_id' => 'branch-1', 'specialty_id' => $specialty, 'school_academic_year_id' => $year, 'guardian_id' => 'g', 'student_batch_id' => 'batch-1', 'gender_id' => 'g', 'relationship_id' => 'r', 'student_source_id' => 's']);
    }

    private function exam(string $id, string $type, string $year, string $start, string $end): void
    {
        DB::table('exams')->insert(['id' => $id, 'school_branch_id' => 'branch-1', 'exam_type_id' => $type, 'school_year_id' => $year, 'max_score' => 70, 'start_date' => $start, 'end_date' => $end]);
    }

    private function service(): ExamService
    {
        return app(ExamService::class);
    }

    private function school(): object
    {
        return (object) ['id' => 'branch-1'];
    }

    public function test_a_student_gets_their_exams_grouped_by_semester(): void
    {
        $groups = $this->service()->getAllExamsByStudentId($this->school(), 'stu-1');

        $this->assertSame(['first', 'second'], array_column($groups, 'semesterId'));
        $this->assertSame(['First Semester', 'Second Semester'], array_column($groups, 'semester'));
        $this->assertSame(['exam-last', 'ca-now', 'exam-now', 'resit-mine'], array_column($groups[0]['exams'], 'exam_id'));
        $this->assertSame(['exam-2-now'], array_column($groups[1]['exams'], 'exam_id'));
    }

    public function test_each_exam_says_what_the_app_shows(): void
    {
        $exams = collect($this->service()->getAllExamsByStudentId($this->school(), 'stu-1')[0]['exams'])->keyBy('exam_id');

        $this->assertSame('First Exam', $exams['exam-now']['exam_name']);
        $this->assertSame('Level 200', $exams['exam-now']['level_name']);
        $this->assertSame('Level 100', $exams['exam-last']['level_name']);
        $this->assertSame('Software Engineering', $exams['exam-now']['specialty_name']);
        $this->assertSame('2026-12-14', $exams['exam-now']['start_date']);
        $this->assertSame('resit', $exams['resit-mine']['exam_kind']);

        $this->assertTrue($exams['exam-now']['timetable_created']);
        $this->assertFalse($exams['ca-now']['timetable_created']);

        // Published results only count once their publication time has come.
        $this->assertTrue($exams['ca-now']['result_released']);
        $this->assertNotNull($exams['ca-now']['result_message']);
        $this->assertFalse($exams['exam-now']['result_released']);
        $this->assertNull($exams['exam-now']['result_message']);
    }

    public function test_a_student_gets_one_semester(): void
    {
        $semester = $this->service()->getExamsByStudentIdSemesterId($this->school(), 'stu-1', 'second');

        $this->assertSame('Second Semester', $semester['semester']);
        $this->assertSame(['exam-2-now'], array_column($semester['exams'], 'exam_id'));
    }

    public function test_upcoming_exams_are_those_not_ended_yet(): void
    {
        $upcoming = $this->service()->getUpcomingExams($this->school(), (object) ['id' => 'stu-1']);

        $this->assertSame(['exam-now', 'resit-mine', 'exam-2-now'], $upcoming->pluck('exam_id')->all());
        $this->assertTrue($upcoming->first()['timetable_published']);
    }

    public function test_a_student_without_a_current_year_still_sees_the_exams_they_sit(): void
    {
        $this->student('stu-2', 'swe-2', null);
        DB::table('exam_candidates')->insert(['id' => 'cand-2', 'school_branch_id' => 'branch-1', 'exam_id' => 'exam-now', 'student_id' => 'stu-2']);

        $groups = $this->service()->getAllExamsByStudentId($this->school(), 'stu-2');

        $this->assertSame(['exam-now'], array_column($groups[0]['exams'], 'exam_id'));
    }

    public function test_a_student_without_a_specialty_is_refused(): void
    {
        $this->student('stu-3', '', 'sy-swe-2');

        $this->expectException(AppException::class);
        $this->service()->getAllExamsByStudentId($this->school(), 'stu-3');
    }
}
