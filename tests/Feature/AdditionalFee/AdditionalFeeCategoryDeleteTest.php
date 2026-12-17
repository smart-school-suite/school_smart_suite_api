<?php

namespace Tests\Feature\AdditionalFee;

use App\Models\Schooladmin;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdditionalFeeCategoryDeleteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        (new RoleSeeder())->run();
        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('school_admins')->insert([
            'id' => 'admin-1', 'first_name' => 'Fon', 'last_name' => 'Nathalie', 'name' => 'Fon Nathalie',
            'email' => 'fon@example.com', 'password' => 'x', 'username' => 'fnathalie', 'school_branch_id' => 'branch-1',
        ]);
        DB::table('additional_fee_categories')->insert([
            ['id' => 'cat-used', 'title' => 'Laboratory', 'school_branch_id' => 'branch-1'],
            ['id' => 'cat-free', 'title' => 'Library', 'school_branch_id' => 'branch-1'],
        ]);
        foreach ([['fee-1', 'paid'], ['fee-2', 'unpaid']] as [$id, $status]) {
            DB::table('additional_fees')->insert([
                'id' => $id, 'reason' => 'Lab', 'amount' => 5000, 'status' => $status, 'school_branch_id' => 'branch-1',
                'specialty_id' => 'swe-1', 'student_id' => 'stu-1', 'additionalfee_category_id' => 'cat-used',
                'due_date' => now()->addMonth()->toDateString(), 'created_at' => now(),
            ]);
        }
        $admin = Schooladmin::find('admin-1');
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');
    }

    public function test_list_includes_fee_counts(): void
    {
        $rows = collect($this->getJson('/api/v1/additional-fee-category')->assertOk()->json('data'))->keyBy('id');

        $this->assertSame(2, (int) $rows['cat-used']['fees_count']);
        $this->assertSame(1, (int) $rows['cat-used']['unpaid_fees_count']);
        $this->assertSame(0, (int) $rows['cat-free']['fees_count']);
    }

    public function test_category_in_use_is_not_deleted(): void
    {
        $this->deleteJson('/api/v1/additional-fee-category/cat-used')->assertStatus(409);

        $this->assertDatabaseHas('additional_fee_categories', ['id' => 'cat-used']);
        $this->assertDatabaseCount('additional_fees', 2);
    }

    public function test_unused_category_is_deleted(): void
    {
        $this->deleteJson('/api/v1/additional-fee-category/cat-free')->assertOk();

        $this->assertDatabaseMissing('additional_fee_categories', ['id' => 'cat-free']);
    }
}
