<?php

namespace Tests\Feature\SchoolExpenses;

use App\Models\Schooladmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ExpenseCategoryStatusTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/expenses-category';
    private const EXPENSES = '/api/v1/school-expenses';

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
            ['id' => 'c-util', 'name' => 'Utilities', 'status' => 'active', 'school_branch_id' => 'branch-1'],
            ['id' => 'c-trip', 'name' => 'Field trips', 'status' => 'active', 'school_branch_id' => 'branch-1'],
            ['id' => 'c-other', 'name' => 'Annex', 'status' => 'active', 'school_branch_id' => 'branch-2'],
        ]);
    }

    private function statusOf(string $id): string
    {
        return DB::table('expense_categories')->where('id', $id)->value('status');
    }

    public function test_a_category_can_be_deactivated_and_activated(): void
    {
        $this->patchJson(self::URL . '/c-util/deactivate')->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->assertSame('inactive', $this->statusOf('c-util'));

        $this->patchJson(self::URL . '/c-util/activate')->assertOk()->assertJsonPath('data.status', 'active');
        $this->assertSame('active', $this->statusOf('c-util'));
    }

    public function test_bulk_status_changes_are_all_or_nothing_and_branch_scoped(): void
    {
        $this->postJson(self::URL . '/bulk-deactivate', ['categoryIds' => ['c-util', 'c-trip']])
            ->assertOk()
            ->assertJsonCount(2, 'data');
        $this->assertSame(['inactive', 'inactive'], [$this->statusOf('c-util'), $this->statusOf('c-trip')]);

        $this->postJson(self::URL . '/bulk-activate', ['categoryIds' => ['c-util', 'c-other']])
            ->assertNotFound()
            ->assertJsonPath('errors.title', 'Expense Category Not Found');
        $this->assertSame('inactive', $this->statusOf('c-util'), 'Nothing changes when one category is not this branch\'s.');
        $this->assertSame('active', $this->statusOf('c-other'));

        $this->postJson(self::URL . '/bulk-activate', ['categoryIds' => []])->assertStatus(422);
    }

    public function test_new_expenses_cannot_use_an_inactive_category_but_existing_ones_keep_it(): void
    {
        DB::table('school_expenses')->insert(['id' => 'e1', 'date' => '2026-11-01', 'amount' => 100, 'school_branch_id' => 'branch-1', 'expenses_category_id' => 'c-util']);
        $this->patchJson(self::URL . '/c-util/deactivate')->assertOk();

        $this->postJson(self::EXPENSES, ['expenses_category_id' => 'c-util', 'date' => '2026-12-01', 'amount' => 50])
            ->assertStatus(409)
            ->assertJsonPath('errors.title', 'Category Inactive');

        $this->putJson(self::EXPENSES . '/e1', ['expenses_category_id' => 'c-util', 'amount' => 120])
            ->assertOk();
        $this->assertEquals(120, DB::table('school_expenses')->where('id', 'e1')->value('amount'), 'Keeping its own inactive category is fine.');

        $this->patchJson(self::URL . '/c-trip/deactivate')->assertOk();
        $this->patchJson(self::EXPENSES . '/bulk-update', ['school_expenses' => [['expense_id' => 'e1', 'expenses_category_id' => 'c-trip']]])
            ->assertStatus(409);
        $this->assertSame('c-util', DB::table('school_expenses')->where('id', 'e1')->value('expenses_category_id'));
    }
}
