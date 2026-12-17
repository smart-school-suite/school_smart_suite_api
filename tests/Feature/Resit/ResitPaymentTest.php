<?php

namespace Tests\Feature\Resit;

use App\Jobs\StatisticalJobs\FinancialJobs\ResitFeeStatJob;
use App\Models\ResitFeeTransactions;
use App\Models\Schooladmin;
use App\Models\Studentresit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Paying resit fees from the admin app: part payments, balances, reversals. */
class ResitPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([ResitFeeStatJob::class]);

        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('school_branches')->insert(['id' => 'branch-2', 'school_id' => 'school-1', 'name' => 'Other', 'abbreviation' => 'OT']);
        DB::table('students')->insert(['id' => 'stu-1', 'name' => 'Ada Lovelace', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.com', 'password' => 'x', 'username' => 'alovelace', 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe', 'guardian_id' => 'g', 'student_batch_id' => 'b', 'gender_id' => 'g', 'relationship_id' => 'r', 'student_source_id' => 's']);
        DB::table('courses')->insert(['id' => 'c-1', 'course_code' => 'MAT101', 'course_title' => 'Calculus I', 'credit' => 3, 'school_branch_id' => 'branch-1', 'semester_id' => 'first']);
        foreach (['r-1' => 'branch-1', 'r-2' => 'branch-1', 'r-x' => 'branch-2'] as $id => $branch) {
            DB::table('student_resits')->insert(['id' => $id, 'payment_status' => 'unpaid', 'fee' => 5000, 'attempts' => 1, 'iscarry_over' => 0, 'school_branch_id' => $branch, 'course_id' => 'c-1', 'exam_id' => 'exam-1', 'student_id' => 'stu-1']);
        }
        DB::table('school_admins')->insert(['id' => 'admin-1', 'first_name' => 'A', 'last_name' => 'A', 'name' => 'A', 'email' => 'a@example.com', 'password' => 'x', 'username' => 'a', 'school_branch_id' => 'branch-1']);
        $admin = Schooladmin::find('admin-1');
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');
    }

    private function pay(float $amount, string $resitId = 'r-1', string $method = 'cash')
    {
        return $this->postJson('/api/v1/resit-payment/pay-resit', ['student_resit_id' => $resitId, 'amount' => $amount, 'payment_method' => $method]);
    }

    private function resitStatus(string $resitId = 'r-1'): string
    {
        return Studentresit::find($resitId)->payment_status;
    }

    public function test_part_payments_add_up_to_paid(): void
    {
        $this->pay(2000)->assertOk();
        $this->assertSame('partially_paid', $this->resitStatus());

        $this->pay(3000)->assertOk();
        $this->assertSame('paid', $this->resitStatus());
    }

    public function test_a_payment_above_the_balance_or_on_a_paid_resit_is_refused(): void
    {
        $this->pay(2000)->assertOk();
        $this->pay(3000.01)->assertStatus(400)->assertJsonPath('errors.title', 'Overpayment Not Allowed');
        $this->pay(3000)->assertOk();
        $this->pay(1)->assertStatus(409);

        $this->assertSame(2, ResitFeeTransactions::count());
    }

    public function test_invalid_amounts_and_methods_are_rejected(): void
    {
        $this->pay(0)->assertStatus(422);
        $this->pay(100, 'r-1', 'pigeon')->assertStatus(422);
    }

    public function test_a_resit_of_another_branch_is_not_found(): void
    {
        $this->pay(100, 'r-x')->assertStatus(404);
    }

    public function test_bulk_pay_checks_every_resit_before_paying_any(): void
    {
        $this->pay(4000, 'r-2')->assertOk();

        // r-2 owes 1000 only: nothing is paid.
        $this->postJson('/api/v1/resit-payment/bulk-pay', ['paymentData' => [
            ['resit_id' => 'r-1', 'amount' => 5000, 'payment_method' => 'cash'],
            ['resit_id' => 'r-2', 'amount' => 2000, 'payment_method' => 'cash'],
        ]])->assertStatus(400);
        $this->assertSame('unpaid', $this->resitStatus('r-1'));

        $this->postJson('/api/v1/resit-payment/bulk-pay', ['paymentData' => [
            ['resit_id' => 'r-1', 'amount' => 2500, 'payment_method' => 'bank_transfer'],
            ['resit_id' => 'r-2', 'amount' => 1000, 'payment_method' => 'cash'],
        ]])->assertOk();
        $this->assertSame('partially_paid', $this->resitStatus('r-1'));
        $this->assertSame('paid', $this->resitStatus('r-2'));
    }

    public function test_reversing_and_deleting_recompute_the_status(): void
    {
        $this->pay(2000)->assertOk();
        $this->pay(3000)->assertOk();
        [$first, $second] = ResitFeeTransactions::orderBy('amount')->get()->all();

        $this->deleteJson("/api/v1/resit-payment/resit-transactions/{$second->id}/reverse")->assertOk();
        $this->assertSame('partially_paid', $this->resitStatus());

        $this->postJson('/api/v1/resit-payment/resit-transactions/bulk-delete', ['transactionIds' => [['transaction_id' => $first->id]]])->assertOk();
        $this->assertSame('unpaid', $this->resitStatus());

        $this->deleteJson("/api/v1/resit-payment/resit-transactions/{$first->id}/reverse")->assertStatus(404);
    }

    public function test_the_lists_report_amount_paid_balance_and_the_student(): void
    {
        $this->pay(2000)->assertOk();

        $resit = collect($this->getJson('/api/v1/student-resit/student-resits')->assertOk()->json('data'))->firstWhere('id', 'r-1');
        $this->assertEquals([2000, 3000, 'partially_paid', 'Ada', 'alovelace'], [$resit['amount_paid'], $resit['balance'], $resit['payment_status'], $resit['first_name'], $resit['username']]);

        $transaction = $this->getJson('/api/v1/resit-payment/resit-transactions')->assertOk()->json('data.0');
        $this->assertEquals([2000, 3000, 'r-1', 'MAT101'], [$transaction['amount_paid'], $transaction['balance'], $transaction['resit_id'], $transaction['course_code']]);
    }
}
