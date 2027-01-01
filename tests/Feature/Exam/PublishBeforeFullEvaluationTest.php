<?php

namespace Tests\Feature\Exam;

use App\Exceptions\AppException;
use App\Http\Resources\Exam\ExamResultResource;
use App\Models\Exam\Exam;
use App\Models\Exam\ExamCandidate;
use App\Models\Student;
use App\Notifications\Student\ExamResultsPublished;
use App\SchoolBranchSetting\Handlers\Exam\AutoCreateExamHandler;
use App\SchoolBranchSetting\Resolvers\SettingUpdateResolver;
use App\Services\Exam\ExamResultPublishPolicy;
use App\Services\Exam\ExamResultService;
use App\Services\ExamEvaluation\CandidateResultService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * The exam setting "Publish Results Before Every Candidate Is Evaluated"
 * (exam.publish_before_full_evaluation): publishing with candidates still to
 * evaluate, and who is told when.
 */
class PublishBeforeFullEvaluationTest extends TestCase
{
    use \Tests\Concerns\ActivatesStudents;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-15 09:00:00');
        Notification::fake();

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
        DB::table('letter_grades')->insert(['id' => 'lg-A', 'letter_grade' => 'A']);
        DB::table('grade_scale_categories')->insert(['id' => 'sys-cat', 'title' => 'Exam', 'exam_type' => 'exam']);
        DB::table('school_grade_scale_categories')->insert(['id' => 'cat-1', 'school_branch_id' => 'branch-1', 'grades_category_id' => 'sys-cat', 'max_score' => 70]);
        DB::table('grade_scales')->insert(['id' => 'g-a', 'school_branch_id' => 'branch-1', 'letter_grade_id' => 'lg-A', 'grades_category_id' => 'cat-1', 'grade_points' => 4.0, 'minimum_score' => 0, 'maximum_score' => 70, 'result' => 'passed', 'resit_result' => 'no_resit', 'performance' => 'Excellent']);
        DB::table('courses')->insert(['id' => 'c-alg', 'course_code' => 'SWE201', 'course_title' => 'Algorithms', 'credit' => 4, 'semester_id' => 'first', 'school_branch_id' => 'branch-1', 'status' => 'active']);
        DB::table('exams')->insert(['id' => 'exam-now', 'school_branch_id' => 'branch-1', 'exam_type_id' => 'exam-1', 'school_year_id' => 'sy-swe-2', 'grades_category_id' => 'cat-1', 'max_score' => 70, 'start_date' => '2026-12-14', 'end_date' => '2026-12-18']);

        // stu-1 is evaluated, stu-2 not yet.
        DB::table('exam_candidates')->insert([
            ['id' => 'cand-1', 'school_branch_id' => 'branch-1', 'exam_id' => 'exam-now', 'student_id' => 'stu-1'],
            ['id' => 'cand-2', 'school_branch_id' => 'branch-1', 'exam_id' => 'exam-now', 'student_id' => 'stu-2'],
        ]);
        $this->score('s-1', 'cand-1');

        DB::table('setting_categories')->insert(['id' => 'cat-exam', 'name' => 'Exam Settings', 'key' => 'exam']);
        DB::table('setting_definations')->insert(['id' => 'def-early', 'name' => 'Publish Results Before Every Candidate Is Evaluated', 'key' => ExamResultPublishPolicy::KEY, 'data_type' => 'boolean', 'default_value' => 'false', 'setting_category_id' => 'cat-exam']);

        $this->activateStudents();
    }

    private function score(string $id, string $candidate): void
    {
        DB::table('exam_scores')->insert(['id' => $id, 'score' => 60, 'school_branch_id' => 'branch-1', 'candidate_id' => $candidate, 'course_id' => 'c-alg', 'exam_id' => 'exam-now', 'grade_id' => 'g-a']);
    }

    private function allowEarly(bool $on = true): void
    {
        DB::table('school_branch_settings')->insert(['id' => 'set-early', 'school_branch_id' => 'branch-1', 'setting_defination_id' => 'def-early', 'value' => json_encode($on)]);
    }

    private function publish(): void
    {
        app(ExamResultService::class)->publishExamResult((object) ['id' => 'branch-1'], (object) ['id' => 'admin-1'], ['exam_id' => 'exam-now', 'status' => 'active']);
    }

    private function resource(): array
    {
        $exam = Exam::with(['examType.semesters', 'schoolYear.specialty.level', 'examCandidate.examScores', 'examResultPublication'])->find('exam-now');
        return (new ExamResultResource($exam))->toArray(Request::create('/'));
    }

    public function test_by_default_every_candidate_must_be_evaluated(): void
    {
        $this->assertFalse($this->resource()['can_publish']);
        $this->assertFalse($this->resource()['publishes_before_full_evaluation']);

        try {
            $this->publish();
            $this->fail('Publishing should be refused.');
        } catch (AppException $e) {
            $this->assertSame(409, $e->getCode());
            $this->assertStringContainsString('1 candidate has not been evaluated yet', $e->getDescription());
        }
        $this->assertDatabaseCount('exam_result_publications', 0);
        Notification::assertNothingSent();
    }

    public function test_with_the_setting_on_results_publish_and_only_evaluated_candidates_are_told(): void
    {
        $this->allowEarly();
        $resource = $this->resource();
        $this->assertTrue($resource['can_publish']);
        $this->assertFalse($resource['is_ready_to_publish']);
        $this->assertSame('pending_evaluation', $resource['publication_status']);

        $this->publish();

        $this->assertDatabaseHas('exam_result_publications', ['exam_id' => 'exam-now']);
        Notification::assertSentTo(Student::find('stu-1'), ExamResultsPublished::class);
        Notification::assertNotSentTo(Student::find('stu-2'), ExamResultsPublished::class);
    }

    public function test_a_candidate_evaluated_after_release_is_told_then(): void
    {
        $this->allowEarly();
        $this->publish();

        $this->score('s-2', 'cand-2');
        app(CandidateResultService::class)->record(ExamCandidate::find('cand-2'));

        Notification::assertSentTo(Student::find('stu-2'), ExamResultsPublished::class);

        // Correcting the mark later does not tell them again.
        DB::table('exam_scores')->where('id', 's-2')->update(['score' => 65]);
        app(CandidateResultService::class)->record(ExamCandidate::find('cand-2'));
        Notification::assertSentToTimes(Student::find('stu-2'), ExamResultsPublished::class, 1);
    }

    public function test_a_candidate_evaluated_before_release_waits_for_the_publication(): void
    {
        $this->score('s-2', 'cand-2');
        app(CandidateResultService::class)->record(ExamCandidate::find('cand-2'));

        Notification::assertNothingSent();
    }

    public function test_even_with_the_setting_on_an_exam_without_candidates_cannot_be_published(): void
    {
        $this->allowEarly();
        DB::table('exam_scores')->delete();
        DB::table('exam_candidates')->delete();

        $this->assertFalse($this->resource()['can_publish']);
        $this->expectException(AppException::class);
        $this->publish();
    }

    public function test_the_setting_is_turned_on_and_off_like_other_switches(): void
    {
        $this->assertInstanceOf(AutoCreateExamHandler::class, app(SettingUpdateResolver::class)->resolve(ExamResultPublishPolicy::KEY));
    }
}
