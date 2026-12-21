<?php

namespace Tests\Feature\Deletion;

use App\Models\Schooladmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Records that other school data depends on are refused with a 409 that
 * says what still uses them; academic years and semesters are never deleted.
 */
class DeletionGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('school_admins')->insert([
            'id' => 'admin-1', 'first_name' => 'Fon', 'last_name' => 'Nathalie', 'name' => 'Fon Nathalie',
            'email' => 'fon@example.com', 'password' => 'x', 'username' => 'fnathalie', 'school_branch_id' => 'branch-1',
        ]);
        DB::table('departments')->insert([
            ['id' => 'dep-1', 'department_name' => 'Engineering', 'school_branch_id' => 'branch-1'],
            ['id' => 'dep-2', 'department_name' => 'Arts', 'school_branch_id' => 'branch-1'],
        ]);
        DB::table('specialties')->insert([
            'id' => 'spec-1', 'specialty_name' => 'Software', 'registration_fee' => 10, 'school_fee' => 100,
            'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'dep-1', 'level_id' => 'lvl-1',
        ]);

        $admin = Schooladmin::find('admin-1');
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');
    }

    private function student(string $id, string $specialty = 'spec-1'): void
    {
        DB::table('students')->insert([
            'id' => $id, 'name' => 'Ade Ndi', 'first_name' => 'Ade', 'last_name' => 'Ndi', 'email' => "$id@example.com",
            'password' => 'x', 'username' => $id, 'school_branch_id' => 'branch-1', 'specialty_id' => $specialty,
            'guardian_id' => 'g-1', 'student_batch_id' => 'b-1', 'relationship_id' => 'r-1', 'gender_id' => 'm',
        ]);
    }

    private function registrationFee(string $id): void
    {
        $this->student("stu-$id");
        DB::table('registration_fees')->insert(['id' => $id, 'amount' => 10, 'student_id' => "stu-$id", 'school_branch_id' => 'branch-1', 'specialty_id' => 'spec-1']);
    }

    public function test_academic_years_are_never_deleted(): void
    {
        DB::table('school_academic_years')->insert(['id' => 'year-1', 'start_date' => '2020-09-01', 'end_date' => '2021-07-01', 'school_branch_id' => 'branch-1', 'system_academic_year_id' => 'sys-year', 'specialty_id' => 'spec-1']);

        $this->deleteJson('/api/v1/school-academic-year/year-1/delete')
            ->assertStatus(409)
            ->assertJsonPath('errors.title', 'Academic Years Are Kept');
        $this->assertDatabaseHas('school_academic_years', ['id' => 'year-1']);
    }

    public function test_semesters_are_never_deleted_singly_or_in_bulk(): void
    {
        DB::table('school_semesters')->insert(['id' => 'sem-1', 'start_date' => '2020-09-01', 'end_date' => '2021-01-01', 'semester_id' => 's', 'school_branch_id' => 'branch-1', 'school_year_id' => 'y', 'status' => 'expired']);

        $this->deleteJson('/api/v1/school-semester/sem-1')->assertStatus(409)->assertJsonPath('errors.title', 'Semesters Are Kept');
        $this->postJson('/api/v1/school-semester/bulk-delete', ['schoolSemesterIds' => [['school_semester_id' => 'sem-1']]])
            ->assertStatus(409)->assertJsonPath('errors.title', 'Semesters Are Kept');
        $this->assertDatabaseHas('school_semesters', ['id' => 'sem-1']);
    }

    public function test_a_department_with_specialties_is_kept_and_an_empty_one_is_deleted(): void
    {
        $this->deleteJson('/api/v1/department/dep-1')
            ->assertStatus(409)
            ->assertJsonPath('errors.title', 'Still In Use');
        $this->assertDatabaseHas('departments', ['id' => 'dep-1']);
        $this->assertDatabaseHas('specialties', ['id' => 'spec-1']);

        $this->deleteJson('/api/v1/department/dep-2')->assertSuccessful();
        $this->assertDatabaseMissing('departments', ['id' => 'dep-2']);
    }

    public function test_a_specialty_with_students_is_kept(): void
    {
        $this->student('stu-1');

        $response = $this->deleteJson('/api/v1/specialty/spec-1')->assertStatus(409);
        $this->assertStringContainsString('1 student', $response->json('errors.description'));
        $this->assertDatabaseHas('students', ['id' => 'stu-1']);
    }

    public function test_a_registration_fee_is_deleted_only_without_payments(): void
    {
        $this->registrationFee('fee-paid');
        $this->registrationFee('fee-open');
        DB::table('registration_fee_transactions')->insert(['id' => 'tx-1', 'transaction_id' => 'T1', 'amount' => 10, 'payment_method' => 'cash', 'school_branch_id' => 'branch-1', 'registrationfee_id' => 'fee-paid']);

        $this->deleteJson('/api/v1/registration-fees/fee-paid')->assertStatus(409)->assertJsonPath('errors.title', 'Still In Use');
        $this->assertDatabaseHas('registration_fees', ['id' => 'fee-paid']);

        $this->deleteJson('/api/v1/registration-fees/fee-open')->assertSuccessful();
        $this->assertDatabaseMissing('registration_fees', ['id' => 'fee-open']);
    }
}
