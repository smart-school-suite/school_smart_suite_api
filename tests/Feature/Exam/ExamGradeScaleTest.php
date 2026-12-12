<?php

namespace Tests\Feature\Exam;

use App\Exceptions\AppException;
use App\Services\Exam\ExamService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The grade scale a student sees for an exam (GET exam/{examId}/grade-scale).
 */
class ExamGradeScaleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('school_branches')->insert([
            ['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN'],
            ['id' => 'branch-2', 'school_id' => 'school-1', 'name' => 'Other', 'abbreviation' => 'OT'],
        ]);
        DB::table('levels')->insert(['id' => 'lvl-2', 'name' => 'Level 200', 'level' => 200, 'program_name' => 'l2', 'level_type_id' => 't']);
        DB::table('system_academic_years')->insert(['id' => 'sys-26', 'name' => '2026/2027', 'year_start' => 2026, 'year_end' => 2027]);
        DB::table('semesters')->insert(['id' => 'first', 'name' => 'First Semester', 'count' => 1, 'program_name' => 's1']);
        DB::table('exam_types')->insert([
            ['id' => 'exam-1', 'exam_name' => 'First Semester Exam', 'semester' => 'first', 'type' => 'exam', 'program_name' => 'e1', 'semester_id' => 'first'],
            ['id' => 'ca-1', 'exam_name' => 'First Semester CA', 'semester' => 'first', 'type' => 'ca', 'program_name' => 'c1', 'semester_id' => 'first'],
        ]);
        DB::table('specialties')->insert(['id' => 'swe-2', 'specialty_name' => 'Software Engineering', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'd', 'level_id' => 'lvl-2']);
        DB::table('school_academic_years')->insert(['id' => 'sy-swe-2', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'specialty_id' => 'swe-2', 'system_academic_year_id' => 'sys-26', 'school_branch_id' => 'branch-1']);

        foreach (['A', 'B', 'C', 'F'] as $letter) {
            DB::table('letter_grades')->insert(['id' => "lg-$letter", 'letter_grade' => $letter]);
        }
        DB::table('grade_scale_categories')->insert(['id' => 'sys-cat', 'title' => 'Level Two Exam', 'exam_type' => 'exam']);
        DB::table('school_grade_scale_categories')->insert([
            ['id' => 'cat-1', 'school_branch_id' => 'branch-1', 'grades_category_id' => 'sys-cat', 'max_score' => 100],
            ['id' => 'cat-2', 'school_branch_id' => 'branch-1', 'grades_category_id' => 'sys-cat', 'max_score' => 100],
        ]);
        $this->grade('g-c', 'C', 2.0, 50, 59.99, 'passed', 'Average', 'cat-1');
        $this->grade('g-a', 'A', 4.0, 70, 100, 'passed', 'Excellent', 'cat-1');
        $this->grade('g-f', 'F', 0.0, 0, 49.99, 'failed', 'Fail', 'cat-1');
        $this->grade('g-b', 'B', 3.0, 60, 69.99, 'passed', 'Good', 'cat-1');
        // Another category's grade, which must not leak into this exam's scale.
        $this->grade('g-other', 'A', 4.0, 80, 100, 'passed', 'Other scale', 'cat-2');

        DB::table('exams')->insert([
            ['id' => 'exam-now', 'school_branch_id' => 'branch-1', 'exam_type_id' => 'exam-1', 'school_year_id' => 'sy-swe-2', 'grades_category_id' => 'cat-1', 'max_score' => 70, 'start_date' => '2026-12-14', 'end_date' => '2026-12-18'],
            ['id' => 'ca-unset', 'school_branch_id' => 'branch-1', 'exam_type_id' => 'ca-1', 'school_year_id' => 'sy-swe-2', 'grades_category_id' => null, 'max_score' => 30, 'start_date' => '2026-10-05', 'end_date' => '2026-10-09'],
        ]);
    }

    private function grade(string $id, string $letter, float $points, float $min, float $max, string $result, string $performance, string $category): void
    {
        DB::table('grade_scales')->insert([
            'id' => $id, 'school_branch_id' => 'branch-1', 'letter_grade_id' => "lg-$letter", 'grades_category_id' => $category,
            'grade_points' => $points, 'minimum_score' => $min, 'maximum_score' => $max,
            'result' => $result, 'resit_result' => $result === 'passed' ? 'no_resit' : 'resit', 'performance' => $performance,
        ]);
    }

    private function scale(string $examId, string $branch = 'branch-1'): array
    {
        return app(ExamService::class)->getExamGradeScale($examId, (object) ['id' => $branch]);
    }

    public function test_it_describes_the_exam_the_scale_belongs_to(): void
    {
        $exam = $this->scale('exam-now')['exam'];

        $this->assertSame('exam-now', $exam['exam_id']);
        $this->assertSame('First Semester Exam', $exam['exam_name']);
        $this->assertSame('exam', $exam['exam_type']);
        $this->assertSame('First Semester', $exam['semester']);
        $this->assertSame('first', $exam['semester_id']);
        $this->assertSame('Level 200', $exam['level_name']);
        $this->assertSame('Software Engineering', $exam['specialty_name']);
        $this->assertEquals(70, $exam['max_score']);
    }

    public function test_it_lists_the_exams_grades_best_first(): void
    {
        $grades = $this->scale('exam-now')['grade_scale']->all();

        $this->assertSame(['A', 'B', 'C', 'F'], array_column($grades, 'grade'));
        $this->assertSame([
            'id' => 'g-b',
            'minimum_score' => 60.0,
            'maximum_score' => 69.99,
            'grade_status' => 'passed',
            'grade' => 'B',
            'determinant' => 'Good',
            'grade_points' => 3.0,
            'resit_result' => 'no_resit',
        ], $grades[1]);
        $this->assertSame('failed', $grades[3]['grade_status']);
    }

    public function test_an_exam_without_a_grade_scale_gets_an_empty_one(): void
    {
        $scale = $this->scale('ca-unset');

        $this->assertSame('ca', $scale['exam']['exam_type']);
        $this->assertCount(0, $scale['grade_scale']);
    }

    public function test_an_exam_of_another_branch_is_not_found(): void
    {
        $this->expectException(AppException::class);
        $this->scale('exam-now', 'branch-2');
    }
}
