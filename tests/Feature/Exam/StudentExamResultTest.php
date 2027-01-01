<?php

namespace Tests\Feature\Exam;

use App\Models\Schooladmin;
use App\Models\Student;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A student's own exam result (GET exam-results/exams/{examId}/students/{studentId}/results).
 */
class StudentExamResultTest extends TestCase
{
    use \Tests\Concerns\ActivatesStudents;
    use RefreshDatabase;

    private const URL = '/api/v1/exam-results/exams/exam-now/students/stu-1/results';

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
        foreach (['stu-1', 'stu-2'] as $id) {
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
        DB::table('exam_candidates')->insert(['id' => 'cand-1', 'school_branch_id' => 'branch-1', 'exam_id' => 'exam-now', 'student_id' => 'stu-1']);
        $this->score('s-1', 'c-alg', 60, 'g-a');
        $this->score('s-2', 'c-mat', 20, 'g-f');

        $this->activateStudents();
    }

    private function grade(string $id, string $letter, float $points, float $min, float $max, string $result, string $performance, string $resit): void
    {
        DB::table('grade_scales')->insert(['id' => $id, 'school_branch_id' => 'branch-1', 'letter_grade_id' => "lg-$letter", 'grades_category_id' => 'cat-1', 'grade_points' => $points, 'minimum_score' => $min, 'maximum_score' => $max, 'result' => $result, 'resit_result' => $resit, 'performance' => $performance]);
    }

    private function score(string $id, string $course, float $score, string $grade): void
    {
        DB::table('exam_scores')->insert(['id' => $id, 'score' => $score, 'school_branch_id' => 'branch-1', 'candidate_id' => 'cand-1', 'course_id' => $course, 'exam_id' => 'exam-now', 'grade_id' => $grade]);
    }

    private function publish(string $at): void
    {
        DB::table('exam_result_publications')->insert(['id' => 'pub-1', 'exam_id' => 'exam-now', 'school_branch_id' => 'branch-1', 'published_at' => $at]);
    }

    private function asStudent(string $id = 'stu-1')
    {
        $student = Student::find($id);
        Sanctum::actingAs($student);
        return $this->actingAs($student, 'student');
    }

    public function test_a_student_gets_their_published_result(): void
    {
        $this->publish('2027-01-10 08:00:00');

        $data = $this->asStudent()->getJson(self::URL)->assertOk()->json('data');

        $this->assertTrue($data['released']);
        $this->assertSame('First Semester Exam', $data['exam']['exam_name']);
        $this->assertSame('First Semester', $data['exam']['semester']);
        $this->assertSame('Software Engineering', $data['exam']['specialty_name']);
        $this->assertEquals(70, $data['exam']['max_score']);

        // GPA weighs grade points by credit: (4 × 4 + 0 × 2) / 6 = 2.67.
        $this->assertSame('passed', $data['result']['exam_status']);
        $this->assertEquals(2.67, $data['result']['gpa']);
        $this->assertEquals(2.0, $data['result']['passing_gpa']);
        $this->assertEquals(80, $data['result']['total_score']);
        $this->assertEquals(140, $data['result']['max_total_score']);
        $this->assertSame(1, $data['result']['courses_passed']);
        $this->assertSame(1, $data['result']['courses_failed']);

        $this->assertSame(['MAT203', 'SWE201'], array_column($data['courses'], 'course_code'));
        $this->assertEquals([
            'course_id' => 'c-mat',
            'course_code' => 'MAT203',
            'course_title' => 'Discrete Mathematics',
            'credit' => 2,
            'score' => 20,
            'max_score' => 70,
            'letter_grade' => 'F',
            'grade_points' => 0,
            'grade_status' => 'failed',
            'determinant' => 'Fail',
            'resit_result' => 'resit',
            'resit_applied' => false,
            'original_letter_grade' => null,
            'original_grade_points' => null,
            'original_grade_status' => null,
            'resit_score' => null,
            'resit_exam_name' => null,
        ], $data['courses'][0]);
    }

    public function test_nothing_is_shown_before_the_result_is_published(): void
    {
        $this->publish('2027-01-20 08:00:00');

        $data = $this->asStudent()->getJson(self::URL)->assertOk()->json('data');

        $this->assertFalse($data['released']);
        $this->assertNull($data['result']);
        $this->assertSame([], $data['courses']);
        $this->assertSame('First Semester Exam', $data['exam']['exam_name']);
    }

    public function test_a_student_cannot_read_another_students_result(): void
    {
        $this->publish('2027-01-10 08:00:00');

        $this->asStudent('stu-2')->getJson(self::URL)->assertForbidden();
    }

    public function test_a_student_without_scores_gets_no_result(): void
    {
        $this->publish('2027-01-10 08:00:00');

        $data = $this->asStudent('stu-2')->getJson('/api/v1/exam-results/exams/exam-now/students/stu-2/results')->assertOk()->json('data');

        $this->assertTrue($data['released']);
        $this->assertNull($data['result']);
        $this->assertSame([], $data['courses']);
    }

    public function test_an_unknown_exam_is_not_found(): void
    {
        $this->asStudent()->getJson('/api/v1/exam-results/exams/nope/students/stu-1/results')->assertNotFound();
    }

    public function test_an_admin_sees_a_result_before_it_is_published(): void
    {
        $admin = Schooladmin::find('admin-1');
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');

        $data = $this->getJson(self::URL)->assertOk()->json('data');

        $this->assertFalse($data['released']);
        $this->assertSame('passed', $data['result']['exam_status']);
    }
}
