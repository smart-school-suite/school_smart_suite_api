<?php

namespace Tests\Feature\RegistrationFee;

use App\Jobs\StatisticalJobs\FinancialJobs\RegistrationFeeStatJob;
use App\Models\RegistrationFee;
use App\Models\RegistrationFeeTransactions;
use App\Models\Schooladmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Paying registration fees from the admin app: part payments, balances, reversals. */
class RegistrationFeePaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([RegistrationFeeStatJob::class]);

        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('specialties')->insert(['id' => 'swe-1', 'specialty_name' => 'SWE', 'registration_fee' => 5000, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'd', 'level_id' => 'lvl-1']);
        DB::table('system_academic_years')->insert(['id' => 'sys-1', 'name' => '2026-2027', 'year_start' => 2026, 'year_end' => 2027]);
        DB::table('school_academic_years')->insert(['id' => 'say-1', 'specialty_id' => 'swe-1', 'school_branch_id' => 'branch-1', 'system_academic_year_id' => 'sys-1', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31']);
        foreach (['stu-1', 'stu-2'] as $id) {
            DB::table('students')->insert(['id' => $id, 'name' => "Student {$id}", 'first_name' => 'S', 'last_name' => $id, 'email' => "$id@example.com", 'password' => 'x', 'username' => $id, 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe-1', 'guardian_id' => 'g', 'student_batch_id' => 'b', 'gender_id' => 'g', 'relationship_id' => 'r', 'student_source_id' => 's']);
        }
        DB::table('registration_fees')->insert([
            ['id' => 'fee-1', 'title' => 'Registration Fees', 'amount' => 5000, 'status' => 'not paid', 'student_id' => 'stu-1', 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe-1', 'school_academic_year_id' => 'say-1', 'created_at' => now()],
            ['id' => 'fee-2', 'title' => 'Registration Fees', 'amount' => 5000, 'status' => 'not paid', 'student_id' => 'stu-2', 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe-1', 'school_academic_year_id' => null, 'created_at' => now()],
        ]);
        DB::table('school_admins')->insert(['id' => 'admin-1', 'first_name' => 'A', 'last_name' => 'A', 'name' => 'A', 'email' => 'a@example.com', 'password' => 'x', 'username' => 'a', 'school_branch_id' => 'branch-1']);
        $admin = Schooladmin::find('admin-1');
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');
    }

    private function pay(float $amount, string $feeId = 'fee-1', string $method = 'cash')
    {
        return $this->postJson('/api/v1/registration-fees/pay', ['registration_fee_id' => $feeId, 'amount' => $amount, 'payment_method' => $method]);
    }

    private function feeStatus(string $feeId = 'fee-1'): string
    {
        return RegistrationFee::find($feeId)->status;
    }

    public function test_part_payments_add_up_to_paid(): void
    {
        $this->pay(2000)->assertOk();
        $this->assertSame('partially_paid', $this->feeStatus());

        $this->pay(3000)->assertOk();
        $this->assertSame('paid', $this->feeStatus());
    }

    public function test_overpayment_and_paying_a_paid_fee_are_refused(): void
    {
        $this->pay(5000.01)->assertStatus(400)->assertJsonPath('errors.title', 'Overpayment Not Allowed');
        $this->pay(5000)->assertOk();
        $this->pay(1)->assertStatus(409);
        $this->pay(0)->assertStatus(422);
        $this->assertSame(1, RegistrationFeeTransactions::count());
    }

    public function test_bulk_pay_checks_every_fee_before_paying_any(): void
    {
        $this->postJson('/api/v1/registration-fees/bulk-pay', ['registration_fee' => [
            ['registration_fee_id' => 'fee-1', 'amount' => 1000, 'payment_method' => 'cash'],
            ['registration_fee_id' => 'fee-2', 'amount' => 6000, 'payment_method' => 'cash'],
        ]])->assertStatus(400);
        $this->assertSame(0, RegistrationFeeTransactions::count());

        $this->postJson('/api/v1/registration-fees/bulk-pay', ['registration_fee' => [
            ['registration_fee_id' => 'fee-1', 'amount' => 5000, 'payment_method' => 'cash'],
            ['registration_fee_id' => 'fee-2', 'amount' => 2500, 'payment_method' => 'bank_transfer'],
        ]])->assertOk();
        $this->assertSame('paid', $this->feeStatus('fee-1'));
        $this->assertSame('partially_paid', $this->feeStatus('fee-2'));
    }

    public function test_reversing_and_deleting_recompute_the_status(): void
    {
        $this->pay(2000)->assertOk();
        $this->pay(3000)->assertOk();
        [$first, $second] = RegistrationFeeTransactions::orderBy('amount')->pluck('id')->all();

        $this->deleteJson("/api/v1/registration-fees/transaction/{$second}/reverse")->assertOk();
        $this->assertSame('partially_paid', $this->feeStatus());

        $this->deleteJson("/api/v1/registration-fees/transaction/{$first}")->assertOk();
        $this->assertSame('not paid', $this->feeStatus());
    }

    public function test_bulk_reverse_and_list_show_balance_and_academic_year(): void
    {
        $this->pay(2000)->assertOk();
        $this->pay(1000, 'fee-2')->assertOk();

        $rows = collect($this->getJson('/api/v1/registration-fees')->assertOk()->json('data'))->keyBy('id');
        $this->assertEquals(2000, $rows['fee-1']['amount_paid']);
        $this->assertEquals(3000, $rows['fee-1']['balance']);
        $this->assertSame('2026-2027', $rows['fee-1']['school_year']);
        $this->assertSame('S', $rows['fee-1']['first_name']);
        $this->assertSame('stu-1', $rows['fee-1']['username']);

        $this->assertSame('stu-2', collect($this->getJson('/api/v1/registration-fees/transactions')->json('data'))->firstWhere('registration_fee_id', 'fee-2')['username']);

        $transactions = $this->getJson('/api/v1/registration-fees/transactions')->assertOk()->json('data');
        $this->assertCount(2, $transactions);

        $this->postJson('/api/v1/registration-fees/transaction/bulk-reverse', [
            'transactionIds' => collect($transactions)->map(fn ($t) => ['transaction_id' => $t['id']])->all(),
        ])->assertOk();
        $this->assertSame('not paid', $this->feeStatus('fee-1'));
        $this->assertSame('not paid', $this->feeStatus('fee-2'));
    }
}
