<?php

namespace Tests\Feature\SchoolExpenses;

use App\Http\Resources\SchoolExpensesResource;
use App\Models\Schooladmin;
use App\Models\SchoolExpenses;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SchoolExpenseDeleteTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/school-expenses';

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('school_branches')->insert([
            ['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN'],
            ['id' => 'branch-2', 'school_id' => 'school-1', 'name' => 'Annex', 'abbreviation' => 'AN'],
        ]);
        DB::table('school_admins')->insert(['id' => 'admin-1', 'first_name' => 'A', 'last_name' => 'A', 'name' => 'A', 'email' => 'a@example.com', 'password' => 'x', 'username' => 'a', 'school_branch_id' => 'branch-1']);
        $admin = Schooladmin::find('admin-1');
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');
        DB::table('expense_categories')->insert([
            ['id' => 'c-1', 'name' => 'Utilities', 'status' => 'active', 'school_branch_id' => 'branch-1'],
            ['id' => 'c-2', 'name' => 'Annex', 'status' => 'active', 'school_branch_id' => 'branch-2'],
        ]);
    }

    private function expense(string $id, string $date = '2026-11-01', string $branch = 'branch-1', string $category = 'c-1'): void
    {
        DB::table('school_expenses')->insert(['id' => $id, 'date' => $date, 'amount' => 100, 'school_branch_id' => $branch, 'expenses_category_id' => $category, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_deleting_a_missing_or_other_branch_expense_is_a_404(): void
    {
        $this->expense('e-other', branch: 'branch-2', category: 'c-2');

        $this->deleteJson(self::URL . '/nope')->assertNotFound()->assertJsonPath('errors.title', 'Expense Not Found');
        $this->deleteJson(self::URL . '/e-other')->assertNotFound();
        $this->assertSame(1, DB::table('school_expenses')->count());
    }

    public function test_bulk_delete_removes_every_selected_expense(): void
    {
        $this->expense('e1');
        $this->expense('e2');
        $this->expense('e3');

        $this->postJson(self::URL . '/bulk-delete', ['expenseIds' => [['expense_id' => 'e1'], ['expense_id' => 'e2']]])
            ->assertOk();

        $this->assertSame(['e3'], DB::table('school_expenses')->pluck('id')->all());
    }

    public function test_bulk_delete_deletes_nothing_when_one_expense_is_missing(): void
    {
        $this->expense('e1');
        $this->expense('e-other', branch: 'branch-2', category: 'c-2');

        $this->postJson(self::URL . '/bulk-delete', ['expenseIds' => [['expense_id' => 'e1'], ['expense_id' => 'e-other']]])
            ->assertNotFound()
            ->assertJsonPath('errors.title', 'Expenses Not Found');

        $this->assertSame(2, DB::table('school_expenses')->count(), 'All or nothing.');
    }

    public function test_bulk_update_accepts_expense_ids(): void
    {
        $this->expense('e1');

        $this->patchJson(self::URL . '/bulk-update', ['school_expenses' => [['expense_id' => 'e1', 'amount' => 250]]])
            ->assertOk();

        $this->assertEquals(250, DB::table('school_expenses')->where('id', 'e1')->value('amount'));
    }

    public function test_the_list_is_newest_first_and_names_the_category_status(): void
    {
        $this->expense('old', '2026-01-10');
        $this->expense('new', '2026-11-20');

        $data = $this->getJson(self::URL)->assertOk()->json('data');

        $this->assertSame(['new', 'old'], array_column($data, 'id'));
        $this->assertSame('active', $data[0]['category_status']);
    }
}
