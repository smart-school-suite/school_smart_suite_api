<?php

namespace Tests\Feature\AdditionalFee;

use App\Models\AdditionalFees;
use App\Models\Schooladmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeleteAdditionalFeeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['branch-1', 'branch-2'] as $branch) {
            DB::table('school_branches')->insert(['id' => $branch, 'school_id' => 'school-1', 'name' => $branch, 'abbreviation' => 'MN']);
        }
        DB::table('specialties')->insert(['id' => 'swe-1', 'specialty_name' => 'SWE', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'd', 'level_id' => 'lvl-1']);
        DB::table('additional_fee_categories')->insert(['id' => 'cat-1', 'title' => 'Lab', 'school_branch_id' => 'branch-1']);
        DB::table('students')->insert(['id' => 'stu-1', 'name' => 'stu-1', 'first_name' => 'stu', 'last_name' => 'one', 'email' => 'stu-1@example.com', 'password' => 'x', 'username' => 'stu-1', 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe-1', 'guardian_id' => 'g', 'student_batch_id' => 'b', 'gender_id' => 'g', 'relationship_id' => 'r', 'student_source_id' => 's']);
        foreach (['fee-1' => 'branch-1', 'fee-2' => 'branch-1', 'fee-other' => 'branch-2'] as $id => $branch) {
            DB::table('additional_fees')->insert(['id' => $id, 'reason' => 'Lab', 'amount' => 10000, 'status' => 'unpaid', 'school_branch_id' => $branch, 'specialty_id' => 'swe-1', 'student_id' => 'stu-1', 'additionalfee_category_id' => 'cat-1', 'due_date' => now()->addMonth()->toDateString()]);
        }

        DB::table('school_admins')->insert(['id' => 'admin-1', 'first_name' => 'A', 'last_name' => 'A', 'name' => 'A', 'email' => 'a@example.com', 'password' => 'x', 'username' => 'a', 'school_branch_id' => 'branch-1']);
        $admin = Schooladmin::find('admin-1');
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');
    }

    private function recordPayment(string $feeId): void
    {
        DB::table('additional_fee_transactions')->insert(['id' => "t-$feeId", 'transaction_id' => "T-$feeId", 'amount' => 1000, 'payment_method' => 'cash', 'fee_id' => $feeId, 'school_branch_id' => 'branch-1']);
    }

    public function test_a_fee_without_payments_is_deleted(): void
    {
        $this->deleteJson('/api/v1/additional-fees/fee-1')->assertSuccessful();
        $this->assertNull(AdditionalFees::find('fee-1'));
    }

    public function test_a_fee_with_payments_is_refused_with_a_clear_error(): void
    {
        $this->recordPayment('fee-1');

        $this->deleteJson('/api/v1/additional-fees/fee-1')->assertStatus(409);
        $this->assertNotNull(AdditionalFees::find('fee-1'));
    }

    public function test_bulk_delete_removes_fees_without_payments(): void
    {
        $this->postJson('/api/v1/additional-fees/bulk-delete', ['feeIds' => [['fee_id' => 'fee-1'], ['fee_id' => 'fee-2']]])->assertSuccessful();
        $this->assertSame(0, AdditionalFees::where('school_branch_id', 'branch-1')->count());
    }

    public function test_bulk_delete_deletes_nothing_when_a_fee_has_payments(): void
    {
        $this->recordPayment('fee-2');

        $this->postJson('/api/v1/additional-fees/bulk-delete', ['feeIds' => [['fee_id' => 'fee-1'], ['fee_id' => 'fee-2']]])->assertStatus(409);
        $this->assertSame(2, AdditionalFees::where('school_branch_id', 'branch-1')->count());
    }

    public function test_bulk_delete_cannot_reach_another_branchs_fee(): void
    {
        $this->postJson('/api/v1/additional-fees/bulk-delete', ['feeIds' => [['fee_id' => 'fee-other']]])->assertStatus(404);
        $this->assertNotNull(AdditionalFees::find('fee-other'));
    }
}
