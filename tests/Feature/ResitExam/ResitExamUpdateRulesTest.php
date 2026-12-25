<?php

namespace Tests\Feature\ResitExam;

use App\Exceptions\AppException;
use App\Services\ResitExam\ResitExamService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A resit exam changes within its rules, as an exam does. */
class ResitExamUpdateRulesTest extends TestCase
{
    use RefreshDatabase;

    private object $school;
    private ResitExamService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->school = (object) ['id' => 'b'];
        $this->service = app(ResitExamService::class);

        DB::table('exam_types')->insert([
            ['id' => 'et', 'exam_name' => 'First Semester Exam', 'semester' => 'first', 'type' => 'exam', 'program_name' => 'HND', 'semester_id' => 'sem-1'],
            ['id' => 'rt', 'exam_name' => 'First Semester Resit', 'semester' => 'first', 'type' => 'resit', 'program_name' => 'HND', 'semester_id' => 'sem-1'],
        ]);
        DB::table('exams')->insert(['id' => 'exam', 'school_branch_id' => 'b', 'exam_type_id' => 'et', 'school_year_id' => 'sy', 'start_date' => '2099-11-01', 'end_date' => '2099-11-20']);
        DB::table('resit_exams')->insert(['id' => 'resit', 'school_branch_id' => 'b', 'exam_type_id' => 'rt', 'school_year_id' => 'sy', 'start_date' => '2099-12-07', 'end_date' => '2099-12-12', 'max_score' => 100]);
        DB::table('resit_exam_references')->insert(['id' => 'ref', 'school_branch_id' => 'b', 'exam_id' => 'exam', 'resit_exam_id' => 'resit']);
    }

    public function test_the_rules_say_what_can_change_and_the_resit_starts_after_its_exam(): void
    {
        $rules = $this->service->getUpdateRules($this->school, 'resit');

        $this->assertSame('upcoming', $rules['status']);
        $this->assertFalse($rules['read_only']);
        $this->assertTrue($rules['fields']['start_date']['editable']);
        $this->assertTrue($rules['fields']['max_score']['editable']);
        $this->assertFalse($rules['fields']['exam_type_id']['editable']);
        $this->assertFalse($rules['fields']['school_year_id']['editable']);
        $this->assertSame('2099-11-21', $rules['fields']['start_date']['min']);
        $this->assertSame('First Semester Exam ends on 20 Nov 2099', $rules['fields']['start_date']['min_reason']);
        $this->assertSame(['First Semester Exam'], array_column($rules['resit_of'], 'name'));
    }

    public function test_dates_and_score_are_updated_within_the_rules(): void
    {
        $exam = $this->service->updateResitExam('resit', ['start_date' => '2099-12-01', 'max_score' => 80], $this->school);

        $this->assertSame('2099-12-01', $exam->start_date->toDateString());
        $this->assertEquals(80, $exam->max_score);
    }

    public function test_a_resit_cannot_start_before_its_exam_ends(): void
    {
        $this->expectException(AppException::class);
        $this->service->updateResitExam('resit', ['start_date' => '2099-11-15'], $this->school);
    }

    public function test_dates_keep_every_timetabled_paper_inside_them(): void
    {
        DB::table('resit_exam_timetable_slots')->insert(['id' => 's', 'school_branch_id' => 'b', 'resit_exam_id' => 'resit', 'course_id' => 'c', 'date' => '2099-12-10', 'start_time' => '08:00:00', 'end_time' => '10:00:00', 'duration' => '120', 'specialty_id' => 'sp', 'level_id' => 'l']);

        $this->assertSame('2099-12-10', $this->service->getUpdateRules($this->school, 'resit')['fields']['end_date']['min']);
        $this->expectException(AppException::class);
        $this->service->updateResitExam('resit', ['end_date' => '2099-12-09'], $this->school);
    }

    public function test_published_results_make_the_resit_read_only(): void
    {
        DB::table('resit_result_publications')->insert(['id' => 'p', 'school_branch_id' => 'b', 'resit_exam_id' => 'resit']);

        $rules = $this->service->getUpdateRules($this->school, 'resit');
        $this->assertTrue($rules['read_only']);
        $this->assertFalse($rules['fields']['end_date']['editable']);

        $this->expectException(AppException::class);
        $this->service->updateResitExam('resit', ['max_score' => 50], $this->school);
    }

    public function test_the_grade_scale_cannot_change_once_resit_scores_are_recorded(): void
    {
        DB::table('grade_scale_categories')->insert(['id' => 'sys', 'title' => 'Resit', 'exam_type' => 'resit']);
        DB::table('letter_grades')->insert(['id' => 'A', 'letter_grade' => 'A']);
        foreach (['old', 'new'] as $id) {
            DB::table('school_grade_scale_categories')->insert(['id' => $id, 'max_score' => 100, 'grades_category_id' => 'sys', 'school_branch_id' => 'b']);
            DB::table('grade_scales')->insert(['id' => "g-{$id}", 'grade_points' => 4, 'result' => 'passed', 'resit_result' => 'no_resit', 'minimum_score' => 50, 'maximum_score' => 100, 'performance' => 'Good', 'school_branch_id' => 'b', 'letter_grade_id' => 'A', 'grades_category_id' => $id]);
        }

        $this->assertSame('old', $this->service->addGradeScale('resit', $this->school, 'old')->grades_category_id);

        DB::table('resit_marks')->insert(['id' => 'm', 'score' => 60, 'school_branch_id' => 'b', 'candidate_id' => 'c', 'resit_id' => 'r', 'resit_exam_id' => 'resit', 'grade_id' => 'g-old']);
        // Linking the same scale again is harmless; another one is refused.
        $this->assertSame('old', $this->service->addGradeScale('resit', $this->school, 'old')->grades_category_id);
        $this->expectException(AppException::class);
        $this->service->addGradeScale('resit', $this->school, 'new');
    }
}
