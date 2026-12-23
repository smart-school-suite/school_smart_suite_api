<?php

namespace Tests\Feature\Resit;

use App\Models\ResitFeeTransactions;
use App\Models\ResitMarks;
use App\Models\Schooladmin;
use App\Models\Studentresit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * "Only Evaluate Paid Resits" (resit.require_payment_for_evaluation) and
 * resit attempts counted from the resit scores.
 *
 * Ada failed Maths, Chemistry and Biology. Each resit costs 3000; she has
 * paid for Maths and Chemistry only.
 */
class ResitPaymentForEvaluationTest extends TestCase
{
    use RefreshDatabase;

    private const CANDIDATE = '11111111-1111-4111-8111-111111111111';
    private const SETTING_ROW = 'bs-require-payment';

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('levels')->insert(['id' => 'lvl-1', 'name' => 'Level 100', 'level' => 100, 'program_name' => 'l1', 'level_type_id' => 't']);
        DB::table('semesters')->insert(['id' => 'sem-1', 'name' => 'First Semester', 'count' => 1, 'program_name' => 's1']);
        DB::table('exam_types')->insert([
            ['id' => 'fse', 'exam_name' => 'First Semester Exam', 'semester' => 'first', 'type' => 'exam', 'program_name' => 'FSE', 'semester_id' => 'sem-1'],
            ['id' => 'fsr', 'exam_name' => 'First Semester Resit', 'semester' => 'first', 'type' => 'resit', 'program_name' => 'FSR', 'semester_id' => 'sem-1'],
        ]);
        DB::table('specialties')->insert(['id' => 'swe', 'specialty_name' => 'SWE', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'd', 'level_id' => 'lvl-1']);
        DB::table('school_academic_years')->insert(['id' => 'sy', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'specialty_id' => 'swe', 'system_academic_year_id' => 'sys', 'school_branch_id' => 'branch-1']);
        DB::table('students')->insert(['id' => 'stu-1', 'name' => 'Ada', 'first_name' => 'Ada', 'last_name' => 'L', 'email' => 'ada@example.com', 'password' => 'x', 'username' => 'ada', 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe', 'guardian_id' => 'g', 'student_batch_id' => 'b', 'gender_id' => 'g', 'relationship_id' => 'r', 'student_source_id' => 's']);
        DB::table('school_admins')->insert(['id' => 'admin-1', 'first_name' => 'Fon', 'last_name' => 'N', 'name' => 'Fon N', 'email' => 'fon@example.com', 'password' => 'x', 'username' => 'fon', 'school_branch_id' => 'branch-1']);

        foreach (['A', 'F'] as $letter) {
            DB::table('letter_grades')->insert(['id' => "lg-$letter", 'letter_grade' => $letter]);
        }
        DB::table('school_grade_scale_categories')->insert(['id' => 'gs-resit', 'school_branch_id' => 'branch-1', 'grades_category_id' => 'sys-resit', 'max_score' => 100]);
        DB::table('grade_scales')->insert([
            ['id' => 'resit-A', 'school_branch_id' => 'branch-1', 'letter_grade_id' => 'lg-A', 'grades_category_id' => 'gs-resit', 'grade_points' => 4.0, 'minimum_score' => 50, 'maximum_score' => 100, 'result' => 'passed', 'resit_result' => 'x', 'performance' => 'A'],
            ['id' => 'resit-F', 'school_branch_id' => 'branch-1', 'letter_grade_id' => 'lg-F', 'grades_category_id' => 'gs-resit', 'grade_points' => 0.0, 'minimum_score' => 0, 'maximum_score' => 49.99, 'result' => 'failed', 'resit_result' => 'x', 'performance' => 'F'],
        ]);

        DB::table('exams')->insert(['id' => 'exam', 'school_branch_id' => 'branch-1', 'exam_type_id' => 'fse', 'school_year_id' => 'sy', 'grades_category_id' => 'gs-resit', 'max_score' => 100, 'start_date' => '2027-01-10', 'end_date' => '2027-01-20']);
        foreach (['maths' => 'MAT101', 'chem' => 'CHM101', 'bio' => 'BIO101'] as $course => $code) {
            DB::table('courses')->insert(['id' => $course, 'course_code' => $code, 'course_title' => ucfirst($course), 'credit' => 3, 'semester_id' => 'sem-1', 'school_branch_id' => 'branch-1', 'status' => 'active']);
            DB::table('student_resits')->insert(['id' => "resit-$course", 'school_branch_id' => 'branch-1', 'student_id' => 'stu-1', 'course_id' => $course, 'exam_id' => 'exam', 'fee' => 3000, 'payment_status' => 'unpaid', 'attempts' => 0, 'iscarry_over' => 0]);
        }

        DB::table('resit_exams')->insert(['id' => 'resit-exam', 'school_branch_id' => 'branch-1', 'exam_type_id' => 'fsr', 'school_year_id' => 'sy', 'grades_category_id' => 'gs-resit', 'max_score' => 100]);
        DB::table('resit_exam_references')->insert(['id' => 'ref', 'school_branch_id' => 'branch-1', 'exam_id' => 'exam', 'resit_exam_id' => 'resit-exam']);
        DB::table('resit_candidates')->insert(['id' => self::CANDIDATE, 'school_branch_id' => 'branch-1', 'resit_exam_id' => 'resit-exam', 'student_id' => 'stu-1']);

        // The setting, as SettingDefinationSeeder and the deploy sync create it (off).
        DB::table('setting_categories')->insert(['id' => 'cat-resit', 'name' => 'Resit Settings', 'key' => 'resit']);
        DB::table('setting_definations')->insert(['id' => 'def-require-payment', 'setting_category_id' => 'cat-resit', 'key' => 'resit.require_payment_for_evaluation', 'name' => 'Only Evaluate Paid Resits', 'data_type' => 'boolean', 'default_value' => 'false']);
        DB::table('school_branch_settings')->insert(['id' => self::SETTING_ROW, 'school_branch_id' => 'branch-1', 'setting_defination_id' => 'def-require-payment', 'value' => 'false']);

        $admin = Schooladmin::find('admin-1');
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');

        $this->pay('resit-maths', 3000);
        $this->pay('resit-chem', 3000);
    }

    private function requirePayment(bool $on): void
    {
        $this->patchJson('/api/v1/school-branch-setting/update', ['setting_id' => self::SETTING_ROW, 'value' => $on])->assertOk();
    }

    private function pay(string $resitId, float $amount)
    {
        return $this->postJson('/api/v1/resit-payment/pay-resit', ['student_resit_id' => $resitId, 'amount' => $amount, 'payment_method' => 'cash']);
    }

    private function helper(): array
    {
        return $this->getJson('/api/v1/resit-evaluation-helper/candidate/' . self::CANDIDATE . '/exam-helper')->assertOk()->json('data');
    }

    private function submit(array $scores)
    {
        return $this->postJson('/api/v1/resit-evaluation/resit-scores/create', [
            'candidate_id' => self::CANDIDATE,
            'scores' => collect($scores)->map(fn($score, $course) => ['resit_id' => "resit-$course", 'score' => $score])->values()->all(),
        ]);
    }

    private function resit(string $course): Studentresit
    {
        return Studentresit::withTrashed()->find("resit-$course");
    }

    public function test_with_the_setting_off_every_resit_can_be_evaluated(): void
    {
        $helper = $this->helper();
        $this->assertFalse($helper['requires_payment']);
        $this->assertEqualsCanonicalizing(['MAT101', 'CHM101', 'BIO101'], array_column($helper['courses'], 'course_code'));
        $this->assertSame([], $helper['unpaid_courses']);

        $this->submit(['maths' => 70, 'chem' => 70, 'bio' => 70])->assertOk();
        $this->assertSame(3, ResitMarks::count());
    }

    public function test_with_the_setting_on_only_the_paid_resits_are_listed(): void
    {
        $this->requirePayment(true);

        $helper = $this->helper();
        $this->assertTrue($helper['requires_payment']);
        $this->assertEqualsCanonicalizing(['MAT101', 'CHM101'], array_column($helper['courses'], 'course_code'));
        $this->assertCount(1, $helper['unpaid_courses']);
        $this->assertEquals(['BIO101', 3000, 0, 3000, 1], [
            $helper['unpaid_courses'][0]['course_code'],
            $helper['unpaid_courses'][0]['resit_fee'],
            $helper['unpaid_courses'][0]['amount_paid'],
            $helper['unpaid_courses'][0]['balance'],
            $helper['unpaid_courses'][0]['attempt'],
        ]);
    }

    public function test_with_the_setting_on_a_score_for_an_unpaid_resit_is_refused_and_nothing_saved(): void
    {
        $this->requirePayment(true);

        $this->submit(['maths' => 70, 'chem' => 70, 'bio' => 70])
            ->assertStatus(400)
            ->assertJsonPath('errors.title', 'Unpaid Resits');
        $this->assertSame(0, ResitMarks::count());

        // Maths and Chemistry alone are evaluated.
        $this->submit(['maths' => 70, 'chem' => 70])->assertOk();
        $this->assertSame(2, ResitMarks::count());

        // A part payment is not enough.
        $this->pay('resit-bio', 1000)->assertOk();
        $this->assertNotContains('BIO101', array_column($this->helper()['courses'], 'course_code'));
    }

    public function test_attempts_are_the_resit_scores_recorded(): void
    {
        $this->assertSame(0, $this->resit('maths')->attempts);

        $this->submit(['maths' => 30])->assertOk(); // failed
        $this->assertSame(1, $this->resit('maths')->attempts);

        $listed = collect($this->getJson('/api/v1/student-resit/student-resits')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(1, $listed['resit-maths']['attempts']);
        $this->assertSame(0, $listed['resit-chem']['attempts']);
    }

    public function test_a_failed_resit_is_paid_again_before_its_next_attempt_is_evaluated(): void
    {
        $this->requirePayment(true);
        $this->submit(['maths' => 30])->assertOk(); // failed: attempt 1 is over

        $maths = $this->resit('maths');
        $this->assertSame('unpaid', $maths->payment_status);
        $this->assertEquals([0, 3000, 3000], [$maths->paidForCurrentAttempt(), $maths->balance(), $maths->paidAmount()]);

        // Before, the balance counted every payment ever made, so this was refused as "already paid".
        $this->pay('resit-maths', 3000)->assertOk();
        $this->assertSame('paid', $this->resit('maths')->payment_status);
    }

    public function test_correcting_a_score_is_allowed_whatever_the_payment(): void
    {
        $this->submit(['maths' => 30])->assertOk(); // failed: owes for attempt 2 now
        $this->requirePayment(true);

        $mark = ResitMarks::first();
        $this->putJson('/api/v1/resit-evaluation/resit-scores/update', [
            'candidate_id' => self::CANDIDATE,
            'scores' => [['score_id' => $mark->id, 'score' => 35]],
        ])->assertOk();

        $this->assertEquals(35, $mark->fresh()->score);
    }

    public function test_a_passed_resit_stays_paid(): void
    {
        $this->submit(['maths' => 80])->assertOk();

        $maths = $this->resit('maths');
        $this->assertTrue($maths->trashed());
        $this->assertEquals([1, 0, 3000, 0], [$maths->attempts, $maths->closedAttempts(), $maths->paidForCurrentAttempt(), $maths->balance()]);
        $this->assertSame('paid', $maths->payment_status);
    }

    public function test_deleting_the_candidates_scores_gives_the_payment_back_to_the_attempt(): void
    {
        $this->submit(['maths' => 30])->assertOk();
        $this->assertSame('unpaid', $this->resit('maths')->payment_status);

        $this->deleteJson('/api/v1/resit-score/candidate/' . self::CANDIDATE . '/resit-exam')->assertOk();

        $maths = $this->resit('maths');
        $this->assertSame(0, $maths->attempts);
        $this->assertSame('paid', $maths->payment_status);
        $this->assertSame(2, ResitFeeTransactions::count());
    }

    public function test_the_setting_only_takes_on_or_off(): void
    {
        $this->patchJson('/api/v1/school-branch-setting/update', ['setting_id' => self::SETTING_ROW, 'value' => 'sometimes'])
            ->assertStatus(400);
    }
}
