<?php

namespace Tests\Feature\AdditionalFee;

use App\Models\AdditionalFees;
use App\Models\AdditionalFeeTransactions;
use App\Models\Schooladmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UpdateAdditionalFeeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('specialties')->insert(['id' => 'swe-1', 'specialty_name' => 'SWE', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'd', 'level_id' => 'lvl-1']);
        DB::table('additional_fee_categories')->insert(['id' => 'cat-1', 'title' => 'Lab', 'school_branch_id' => 'branch-1']);
        DB::table('additional_fee_categories')->insert(['id' => 'cat-2', 'title' => 'Sports', 'school_branch_id' => 'branch-1']);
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

    private function update(array $data, string $feeId = 'fee-1')
    {
        return $this->putJson("/api/v1/additional-fees/{$feeId}", $data);
    }

    public function test_an_unpaid_fee_can_change_everything(): void
    {
        $due = now()->addDays(10)->toDateString();
        $this->update([
            'amount' => 12000,
            'additionalfee_category_id' => 'cat-2',
            'due_date' => $due,
            'reason' => 'Sports kit for the season',
        ])->assertSuccessful();

        $fee = AdditionalFees::find('fee-1');
        $this->assertEquals(12000, $fee->amount);
        $this->assertSame('cat-2', $fee->additionalfee_category_id);
        $this->assertSame($due, \Illuminate\Support\Carbon::parse($fee->due_date)->toDateString());
    }

    public function test_a_partly_paid_fee_keeps_its_category_but_can_change_amount_and_date(): void
    {
        $this->pay(4000)->assertSuccessful();

        $this->update(['additionalfee_category_id' => 'cat-2'])->assertStatus(409);
        $this->assertSame('cat-1', AdditionalFees::find('fee-1')->additionalfee_category_id);

        // Sending the current category is not a change.
        $this->update(['additionalfee_category_id' => 'cat-1', 'amount' => 15000])->assertSuccessful();
        $this->update(['due_date' => now()->addDays(3)->toDateString()])->assertSuccessful();
        $this->assertEquals(15000, AdditionalFees::find('fee-1')->amount);
    }

    public function test_a_fully_paid_fee_only_takes_a_new_reason(): void
    {
        $this->pay(10000)->assertSuccessful();

        $this->update(['amount' => 12000])->assertStatus(409);
        $this->update(['due_date' => now()->addDays(3)->toDateString()])->assertStatus(409);
        $this->update(['additionalfee_category_id' => 'cat-2'])->assertStatus(409);
        $this->assertSame('paid', $this->feeStatus());
        $this->assertEquals(10000, AdditionalFees::find('fee-1')->amount);

        $this->update(['reason' => 'Laboratory equipment contribution'])->assertSuccessful();
        $this->assertSame('Laboratory equipment contribution', AdditionalFees::find('fee-1')->reason);
    }

    public function test_bulk_update_refuses_locked_changes_and_rolls_back(): void
    {
        $this->pay(10000, 'fee-2')->assertSuccessful();

        $this->patchJson('/api/v1/additional-fees/bulk-update', ['additional_fee' => [
            ['fee_id' => 'fee-1', 'amount' => 11000],
            ['fee_id' => 'fee-2', 'amount' => 11000],
        ]])->assertStatus(400);

        $this->assertEquals(10000, AdditionalFees::find('fee-1')->amount);
        $this->assertEquals(10000, AdditionalFees::find('fee-2')->amount);
    }

    public function test_the_list_reports_the_locked_fields(): void
    {
        $this->pay(10000)->assertSuccessful();
        $this->pay(2000, 'fee-2')->assertSuccessful();

        $rows = collect($this->getJson('/api/v1/additional-fees')->assertOk()->json('data'))->keyBy('id');
        $this->assertEqualsCanonicalizing(['additionalfee_category_id', 'amount', 'due_date'], array_keys($rows['fee-1']['locked_fields']));
        $this->assertSame(['additionalfee_category_id'], array_keys($rows['fee-2']['locked_fields']));
        $this->assertSame('cat-1', $rows['fee-2']['additionalfee_category_id']);
    }
}
