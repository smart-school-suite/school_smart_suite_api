<?php

namespace Tests\Feature\Regression;

use App\Models\Schooladmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Admin actions that used to fail or do nothing:
 *  - deleting a missing department, or deactivating an inactive one, answered 500;
 *  - (de)activating a missing course crashed reading the status of null;
 *  - bulk delete/activate/deactivate of students emptied the id list before the loop;
 *  - models declared $incrementing = 'false' (a truthy string), so a new
 *    expense reported a database row number instead of its uuid.
 */
class AdminActionErrorHandlingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('school_admins')->insert(['id' => 'admin-1', 'first_name' => 'A', 'last_name' => 'A', 'name' => 'A', 'email' => 'a@example.com', 'password' => 'x', 'username' => 'a', 'school_branch_id' => 'branch-1']);
        $admin = Schooladmin::find('admin-1');
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');
    }

    private function student(string $id, string $status = 'active'): void
    {
        DB::table('students')->insert(['id' => $id, 'name' => "Student {$id}", 'first_name' => 'S', 'last_name' => $id, 'email' => "{$id}@example.com", 'password' => 'x', 'username' => $id, 'school_branch_id' => 'branch-1', 'specialty_id' => 'sp', 'guardian_id' => 'g', 'student_batch_id' => 'b', 'gender_id' => 'g', 'relationship_id' => 'r', 'student_source_id' => 's', 'status' => $status]);
    }

    public function test_a_missing_department_is_not_found_and_an_inactive_one_cannot_be_deactivated_again(): void
    {
        DB::table('departments')->insert(['id' => 'd-1', 'department_name' => 'Arts', 'description' => 'x', 'status' => 'inactive', 'school_branch_id' => 'branch-1']);

        $this->deleteJson('/api/v1/department/missing')->assertNotFound();
        $this->postJson('/api/v1/department/missing/activate')->assertNotFound();
        $this->postJson('/api/v1/department/d-1/deactivate')->assertStatus(400);
    }

    public function test_activating_or_deactivating_a_missing_course_is_not_found(): void
    {
        $this->postJson('/api/v1/course/missing/activate')->assertNotFound();
        $this->postJson('/api/v1/course/missing/deactivate')->assertNotFound();
    }

    public function test_bulk_student_actions_apply_to_every_selected_student(): void
    {
        foreach (['s-1', 's-2', 's-3'] as $id) {
            $this->student($id);
        }
        $ids = fn(array $list) => ['studentIds' => array_map(fn($id) => ['student_id' => $id], $list)];

        $this->postJson('/api/v1/student/bulk-deactivate', $ids(['s-1', 's-2']))->assertSuccessful();
        $this->assertSame(['inactive', 'inactive', 'active'], DB::table('students')->orderBy('id')->pluck('status')->all());

        $this->postJson('/api/v1/student/bulk-activate', $ids(['s-1']))->assertSuccessful();
        $this->assertSame('active', DB::table('students')->where('id', 's-1')->value('status'));

        $this->postJson('/api/v1/student/bulk-delete', $ids(['s-2', 's-3']))->assertSuccessful();
        $this->assertSame(['s-1'], DB::table('students')->pluck('id')->all());
    }

    public function test_a_new_expense_reports_its_own_id(): void
    {
        DB::table('expense_categories')->insert(['id' => 'c-1', 'name' => 'Stationery', 'status' => 'active', 'school_branch_id' => 'branch-1']);

        $id = $this->postJson('/api/v1/school-expenses', ['expenses_category_id' => 'c-1', 'date' => '2026-12-05', 'amount' => 5000])
            ->assertCreated()
            ->json('data.id');

        $this->assertTrue(Str::isUuid($id));
        $this->assertSame($id, DB::table('school_expenses')->value('id'));
        $this->deleteJson("/api/v1/school-expenses/{$id}")->assertSuccessful();
        $this->assertSame(0, DB::table('school_expenses')->count());
    }
}
