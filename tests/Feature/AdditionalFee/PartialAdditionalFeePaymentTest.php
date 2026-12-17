<?php

namespace Tests\Feature\AdditionalFee;

use App\Models\AdditionalFees;
use App\Models\AdditionalFeeTransactions;
use App\Models\Schooladmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PartialAdditionalFeePaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('specialties')->insert(['id' => 'swe-1', 'specialty_name' => 'SWE', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'd', 'level_id' => 'lvl-1']);
        DB::table('additional_fee_categories')->insert(['id' => 'cat-1', 'title' => 'Lab', 'school_branch_id' => 'branch-1']);
        DB::table('students')->insert(['id' => 'stu-1', 'name' => 'stu-1', 'first_name' => 'stu', 'last_name' => 'one', 'email' => 'stu-1@example.com', 'password' => 'x', 'username' => 'stu-1', 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe-1', 'guardian_id' => 'g', 'student_batch_id' => 'b', 'gender_id' => 'g', 'relationship_id' => 'r', 'student_source_id' => 's']);
        foreach (['fee-1', 'fee-2'] as $id) {
            DB::table('additional_fees')->insert(['id' => $id, 'reason' => 'Lab', 'amount' => 10000, 'status' => 'unpaid', 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe-1', 'student_id' => 'stu-1', 'additionalfee_category_id' => 'cat-1', 'due_date' => now()->addMonth()->toDateString()]);
        }

        DB::table('school_admins')->insert(['id' => 'admin-1', 'first_name' => 'A', 'last_name' => 'A', 'name' => 'A', 'email' => 'a@example.com', 'password' => 'x', 'username' => 'a', 'school_branch_id' => 'branch-1']);
        $admin = Schooladmin::find('admin-1');
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');
    }

    private function pay(float $amount, string $feeId = 'fee-1')
    {
        return $this->postJson('/api/v1/additional-fees/pay', ['fee_id' => $feeId, 'amount' => $amount, 'payment_method' => 'cash']);
    }

    private function feeStatus(string $feeId = 'fee-1'): string
    {
        return AdditionalFees::find($feeId)->status;
    }

    public function test_a_part_payment_leaves_the_fee_partially_paid(): void
    {
        $this->pay(4000)->assertSuccessful();

        $this->assertSame('partially_paid', $this->feeStatus());
        $this->assertSame(6000.0, AdditionalFees::find('fee-1')->balance());
    }

    public function test_payments_that_cover_the_amount_mark_the_fee_paid(): void
    {
        $this->pay(4000)->assertSuccessful();
        $this->pay(6000)->assertSuccessful();

        $this->assertSame('paid', $this->feeStatus());
        $this->assertSame(2, AdditionalFeeTransactions::count());
    }

    public function test_a_payment_above_the_remaining_balance_is_rejected(): void
    {
        $this->pay(4000)->assertSuccessful();
        $this->pay(6000.01)->assertStatus(400);

        $this->assertSame('partially_paid', $this->feeStatus());
        $this->assertSame(1, AdditionalFeeTransactions::count());
    }

    public function test_a_zero_payment_is_rejected(): void
    {
        $this->pay(0)->assertStatus(422);
    }

    public function test_reversing_a_payment_recomputes_the_status(): void
    {
        $this->pay(4000)->assertSuccessful();
        $this->pay(6000)->assertSuccessful();
        $last = AdditionalFeeTransactions::where('amount', 6000)->first();

        $this->deleteJson("/api/v1/additional-fees/transaction/{$last->id}/reverse")->assertSuccessful();
        $this->assertSame('partially_paid', $this->feeStatus());

        $first = AdditionalFeeTransactions::first();
        $this->postJson('/api/v1/additional-fees/transaction/bulk-reverse', ['transactionIds' => [['transaction_id' => $first->id]]])->assertSuccessful();
        $this->assertSame('unpaid', $this->feeStatus());
    }

    public function test_bulk_pay_accepts_part_payments_and_caps_each_fee_at_its_balance(): void
    {
        $this->postJson('/api/v1/additional-fees/bulk-pay', ['additional_fee' => [
            ['fee_id' => 'fee-1', 'amount' => 2500, 'payment_method' => 'cash'],
            ['fee_id' => 'fee-2', 'amount' => 10000, 'payment_method' => 'cash'],
        ]])->assertSuccessful();

        $this->assertSame('partially_paid', $this->feeStatus('fee-1'));
        $this->assertSame('paid', $this->feeStatus('fee-2'));

        // Two rows for one fee that together exceed its 7,500 balance.
        $this->postJson('/api/v1/additional-fees/bulk-pay', ['additional_fee' => [
            ['fee_id' => 'fee-1', 'amount' => 5000, 'payment_method' => 'cash'],
            ['fee_id' => 'fee-1', 'amount' => 5000, 'payment_method' => 'cash'],
        ]])->assertStatus(400);
        $this->assertSame(2, AdditionalFeeTransactions::count());
    }

    public function test_the_amount_cannot_drop_below_what_was_paid_and_changes_recompute_the_status(): void
    {
        $this->pay(4000)->assertSuccessful();

        $this->putJson('/api/v1/additional-fees/fee-1', ['amount' => 3000])->assertStatus(409);
        $this->assertSame('partially_paid', $this->feeStatus());

        $this->putJson('/api/v1/additional-fees/fee-1', ['amount' => 4000])->assertSuccessful();
        $this->assertSame('paid', $this->feeStatus());
    }

    public function test_the_list_reports_amount_paid_and_balance(): void
    {
        $this->pay(4000)->assertSuccessful();

        $fee = collect($this->getJson('/api/v1/additional-fees')->assertOk()->json('data'))->firstWhere('id', 'fee-1');
        $this->assertEquals(4000, $fee['amount_paid']);
        $this->assertEquals(6000, $fee['balance']);
        $this->assertSame('partially_paid', $fee['status']);
    }

    public function test_the_transactions_list_describes_the_fee_and_student(): void
    {
        $this->pay(4000)->assertSuccessful();

        $row = $this->getJson('/api/v1/additional-fees/additional-fee-transactions')->assertOk()->json('data.0');
        $this->assertSame('fee-1', $row['fee_id']);
        $this->assertEquals(4000, $row['amount_paid']);
        $this->assertEquals(6000, $row['balance']);
        $this->assertSame('partially_paid', $row['fee_status']);
        $this->assertSame('Lab', $row['reason']);
        $this->assertSame('Lab', $row['category']);
        $this->assertSame('stu-1', $row['username']);
    }
}
