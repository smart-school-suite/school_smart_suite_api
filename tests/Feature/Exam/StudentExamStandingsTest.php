<?php

namespace Tests\Feature\Exam;

use App\Models\Schooladmin;
use App\Models\Student;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StudentExamStandingsTest extends TestCase
{
    use \Tests\Concerns\ActivatesStudents;
    use RefreshDatabase;

    private const URL = '/api/v1/exam-results/exams/exam-now/students/stu-1/standings';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-15 09:00:00');

        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('levels')->insert(['id' => 'lvl-2', 'name' => 'Level 200', 'level' => 200, 'program_name' => 'l2', 'level_type_id' => 't']);
        DB::table('system_academic_years')->insert(['id' => 'sys-26', 'name' => '2026/2027', 'year_start' => 2026, 'year_end' => 2027]);
        DB::table('semesters')->insert(['id' => 'first', 'name' => 'First Semester', 'count' => 1, 'program_name' => 's1']);
        DB::table('exam_types')->insert(['id' => 'exam-1', 'exam_name' => 'First Semester Exam', 'semester' => 'first', 'type' => 'exam', 'program_name' => 'e1', 'semester_id' => 'first']);
        DB::table('specialties')->insert(['id' => 'swe-2', 'specialty_name' => 'Software Engineering', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'd', 'level_id' => 'lvl-2']);
        DB::table('school_academic_years')->insert(['id' => 'sy-swe-2', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'specialty_id' => 'swe-2', 'system_academic_year_id' => 'sys-26', 'school_branch_id' => 'branch-1']);
        foreach (['stu-1', 'stu-2', 'stu-3', 'stu-4'] as $id) {
            DB::table('students')->insert(['id' => $id, 'name' => $id, 'first_name' => $id, 'last_name' => 'L', 'email' => "$id@example.com", 'password' => 'x', 'username' => $id, 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe-2', 'school_academic_year_id' => 'sy-swe-2', 'guardian_id' => 'g', 'student_batch_id' => 'batch-1', 'gender_id' => 'g', 'relationship_id' => 'r', 'student_source_id' => 's']);
        }
        DB::table('school_admins')->insert(['id' => 'admin-1', 'first_name' => 'Fon', 'last_name' => 'N', 'name' => 'Fon N', 'email' => 'fon@example.com', 'password' => 'x', 'username' => 'fon', 'school_branch_id' => 'branch-1']);

        foreach (['A', 'C', 'F'] as $letter) {
            DB::table('letter_grades')->insert(['id' => "lg-$letter", 'letter_grade' => $letter]);
        }
        DB::table('grade_scale_categories')->insert(['id' => 'sys-cat', 'title' => 'Exam', 'exam_type' => 'exam']);
        DB::table('school_grade_scale_categories')->insert(['id' => 'cat-1', 'school_branch_id' => 'branch-1', 'grades_category_id' => 'sys-cat', 'max_score' => 70]);
        $this->grade('g-a', 'A', 4.0, 56, 70, 'passed', 'Excellent', 'no_resit');
        $this->grade('g-c', 'C', 2.0, 35, 55.99, 'passed', 'Average', 'no_resit');
        $this->grade('g-f', 'F', 0.0, 0, 34.99, 'failed', 'Fail', 'resit');

        DB::table('courses')->insert([
            ['id' => 'c-alg', 'course_code' => 'SWE201', 'course_title' => 'Algorithms', 'credit' => 4, 'semester_id' => 'first', 'school_branch_id' => 'branch-1', 'status' => 'active'],
            ['id' => 'c-mat', 'course_code' => 'MAT203', 'course_title' => 'Discrete Mathematics', 'credit' => 2, 'semester_id' => 'first', 'school_branch_id' => 'branch-1', 'status' => 'active'],
        ]);
        DB::table('exams')->insert(['id' => 'exam-now', 'school_branch_id' => 'branch-1', 'exam_type_id' => 'exam-1', 'school_year_id' => 'sy-swe-2', 'grades_category_id' => 'cat-1', 'max_score' => 70, 'start_date' => '2026-12-14', 'end_date' => '2026-12-18']);
        // stu-2 is best; stu-1 and stu-3 tie; stu-4 did not sit the exam.
        $this->candidate('stu-1', ['c-alg' => [60, 'g-a'], 'c-mat' => [20, 'g-f']]);
        $this->candidate('stu-2', ['c-alg' => [65, 'g-a'], 'c-mat' => [60, 'g-a']]);
        $this->candidate('stu-3', ['c-alg' => [60, 'g-a'], 'c-mat' => [20, 'g-f']]);
        DB::table('student_avatars')->insert(['id' => '00000000-0000-0000-0000-000000000001', 'student_id' => 'stu-2', 'school_branch_id' => 'branch-1', 'object_key' => 'avatars/stu-2.jpg', 'mime_type' => 'image/jpeg', 'size_bytes' => 10, 'is_current' => true, 'created_at' => '2026-10-01 09:00:00']);

        $this->activateStudents();
    }

    private function grade(string $id, string $letter, float $points, float $min, float $max, string $result, string $performance, string $resit): void
    {
        DB::table('grade_scales')->insert(['id' => $id, 'school_branch_id' => 'branch-1', 'letter_grade_id' => "lg-$letter", 'grades_category_id' => 'cat-1', 'grade_points' => $points, 'minimum_score' => $min, 'maximum_score' => $max, 'result' => $result, 'resit_result' => $resit, 'performance' => $performance]);
    }

    private function candidate(string $student, array $scores): void
    {
        DB::table('exam_candidates')->insert(['id' => "cand-$student", 'school_branch_id' => 'branch-1', 'exam_id' => 'exam-now', 'student_id' => $student]);
        foreach ($scores as $course => [$score, $grade]) {
            DB::table('exam_scores')->insert(['id' => "s-$student-$course", 'score' => $score, 'school_branch_id' => 'branch-1', 'candidate_id' => "cand-$student", 'course_id' => $course, 'exam_id' => 'exam-now', 'grade_id' => $grade]);
        }
    }

    private function publish(string $at = '2027-01-10 09:00:00'): void
    {
        DB::table('exam_result_publications')->insert(['id' => 'pub-1', 'exam_id' => 'exam-now', 'school_branch_id' => 'branch-1', 'published_at' => $at]);
    }

    private function asStudent(string $id = 'stu-1')
    {
        $student = Student::find($id);
        Sanctum::actingAs($student);
        return $this->actingAs($student, 'student');
    }

    public function test_a_student_sees_the_standings_and_their_own_position(): void
    {
        $this->publish();
        $data = $this->asStudent()->getJson(self::URL)->assertOk()->json('data');

        $this->assertTrue($data['released']);
        $this->assertSame(3, $data['total_candidates']);
        $this->assertSame(['stu-2', 'stu-1', 'stu-3'], array_column($data['standings'], 'student_id'));
        $this->assertSame([1, 2, 2], array_column($data['standings'], 'position'));
        $this->assertSame([false, true, true], array_column($data['standings'], 'tied'));
        $this->assertSame([false, true, false], array_column($data['standings'], 'is_me'));
        $this->assertSame('avatars/stu-2.jpg', $data['standings'][0]['avatar_object_key']);
        $this->assertEquals(['position' => 2, 'tied' => true, 'gpa' => 2.67, 'total_score' => 80, 'exam_status' => 'passed'], $data['me']);
    }

    public function test_everyones_gpa_is_shown_but_not_their_scores(): void
    {
        $this->publish();
        $rows = $this->asStudent()->getJson(self::URL)->assertOk()->json('data.standings');

        $this->assertSame(['position', 'tied', 'student_id', 'name', 'avatar_object_key', 'gpa', 'is_me'], array_keys($rows[0]));
        $this->assertEquals([4.0, 2.67, 2.67], array_column($rows, 'gpa'));
    }

    public function test_standings_stay_hidden_until_results_are_published(): void
    {
        $this->publish('2027-02-01 09:00:00');
        $data = $this->asStudent()->getJson(self::URL)->assertOk()->json('data');

        $this->assertFalse($data['released']);
        $this->assertSame([], $data['standings']);
        $this->assertNull($data['me']);
    }

    public function test_a_student_cannot_ask_as_someone_else(): void
    {
        $this->publish();
        $this->asStudent('stu-2')->getJson(self::URL)->assertForbidden();
    }

    public function test_a_student_who_did_not_sit_the_exam_is_refused(): void
    {
        $this->publish();
        $this->asStudent('stu-4')->getJson('/api/v1/exam-results/exams/exam-now/students/stu-4/standings')->assertForbidden();
    }

    public function test_an_unknown_exam_is_not_found(): void
    {
        $this->asStudent()->getJson('/api/v1/exam-results/exams/nope/students/stu-1/standings')->assertNotFound();
    }

    public function test_a_school_admin_sees_the_standings_before_publication(): void
    {
        $admin = Schooladmin::find('admin-1');
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');

        $this->assertCount(3, $this->getJson(self::URL)->assertOk()->json('data.standings'));
    }
}
