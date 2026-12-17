<?php

namespace Tests\Feature\AdditionalFee;

use App\Models\Schooladmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Activating and deactivating fee categories, and billing only active ones. */
class AdditionalFeeCategoryStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('school_branches')->insert(['id' => 'branch-2', 'school_id' => 'school-1', 'name' => 'Other', 'abbreviation' => 'OT']);
        DB::table('specialties')->insert(['id' => 'swe-1', 'specialty_name' => 'SWE', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'd', 'level_id' => 'lvl-1']);
        DB::table('additional_fee_categories')->insert([
            ['id' => 'cat-1', 'title' => 'Lab', 'school_branch_id' => 'branch-1', 'status' => 'active'],
            ['id' => 'cat-2', 'title' => 'Library', 'school_branch_id' => 'branch-1', 'status' => 'active'],
            ['id' => 'cat-x', 'title' => 'Sports', 'school_branch_id' => 'branch-2', 'status' => 'active'],
        ]);
        DB::table('students')->insert(['id' => 'stu-1', 'name' => 'stu', 'first_name' => 's', 'last_name' => 't', 'email' => 'stu@example.com', 'password' => 'x', 'username' => 'stu', 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe-1', 'guardian_id' => 'g', 'student_batch_id' => 'b', 'gender_id' => 'g', 'relationship_id' => 'r', 'student_source_id' => 's']);
        DB::table('school_admins')->insert(['id' => 'admin-1', 'first_name' => 'A', 'last_name' => 'A', 'name' => 'A', 'email' => 'a@example.com', 'password' => 'x', 'username' => 'a', 'school_branch_id' => 'branch-1']);
        $admin = Schooladmin::find('admin-1');
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');
    }

    private function categoryStatus(string $id): string
    {
        return DB::table('additional_fee_categories')->where('id', $id)->value('status');
    }

    public function test_single_activate_and_deactivate(): void
    {
        $this->patchJson('/api/v1/additional-fee-category/cat-1/deactivate')->assertOk();
        $this->assertSame('inactive', $this->categoryStatus('cat-1'));

        $this->patchJson('/api/v1/additional-fee-category/cat-1/activate')->assertOk();
        $this->assertSame('active', $this->categoryStatus('cat-1'));
    }

    public function test_bulk_changes_nothing_when_a_category_is_not_in_the_branch(): void
    {
        $this->postJson('/api/v1/additional-fee-category/bulk-deactivate', ['categoryIds' => ['cat-1', 'cat-x']])->assertStatus(404);
        $this->assertSame('active', $this->categoryStatus('cat-1'));

        $this->postJson('/api/v1/additional-fee-category/bulk-deactivate', ['categoryIds' => ['cat-1', 'cat-2']])->assertOk();
        $this->assertSame('inactive', $this->categoryStatus('cat-1'));
        $this->assertSame('inactive', $this->categoryStatus('cat-2'));
    }

    public function test_an_inactive_category_cannot_be_billed(): void
    {
        DB::table('additional_fee_categories')->where('id', 'cat-1')->update(['status' => 'inactive']);

        $this->postJson('/api/v1/additional-fees/bulk-bill', ['fee_details' => [[
            'student_id' => 'stu-1', 'reason' => 'Lab', 'additionalfee_category_id' => 'cat-1', 'amount' => 1000,
        ]]])->assertStatus(422);

        $this->assertDatabaseCount('additional_fees', 0);
    }
}
