<?php

namespace Tests\Feature\Student;

use App\Events\Student\StudentRegistered;
use App\Models\Schooladmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use App\Models\Role;
use Tests\TestCase;

/**
 * Deleting students: only students without history can be deleted, their
 * disposable records go with them, and the check endpoint says who can go.
 */
class StudentDeletionTest extends TestCase
{
    use RefreshDatabase;

    private const REGISTER = '/api/v1/auth/student/register';

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Event::fake([StudentRegistered::class]);

        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('levels')->insert(['id' => 'level-1', 'name' => 'Level 100', 'level' => '100', 'program_name' => 'HND', 'level_type_id' => 'lt-1']);
        DB::table('departments')->insert(['id' => 'dept-1', 'department_name' => 'Engineering', 'school_branch_id' => 'branch-1']);
        $specialty = ['registration_fee' => 0, 'school_fee' => 0, 'level_id' => 'level-1', 'department_id' => 'dept-1', 'school_branch_id' => 'branch-1'];
        DB::table('specialties')->insert([
            $specialty + ['id' => 'spec-1', 'specialty_name' => 'Software Engineering', 'status' => 'active'],
            $specialty + ['id' => 'spec-off', 'specialty_name' => 'Closed', 'status' => 'inactive'],
        ]);
        DB::table('parents')->insert(['id' => 'guardian-1', 'name' => 'Paul Parent', 'address' => 'A', 'phone' => '670000000', 'school_branch_id' => 'branch-1']);
        DB::table('student_batches')->insert(['id' => 'batch-1', 'name' => '2026 Intake', 'description' => 'x', 'status' => 'active', 'school_branch_id' => 'branch-1']);
        DB::table('stu_par_relationships')->insert(['id' => 'rel-1', 'name' => 'Father', 'status' => 'active']);
        DB::table('genders')->insert(['id' => 'gender-1', 'name' => 'Female', 'status' => 'active']);
        DB::table('student_sources')->insert(['id' => 'source-1', 'name' => 'Website', 'description' => 'Online', 'status' => 'active']);
        DB::table('school_admins')->insert([
            'id' => 'admin-1', 'first_name' => 'A', 'last_name' => 'A', 'name' => 'A', 'email' => 'admin@x.com',
            'password' => 'x', 'username' => 'admin', 'school_branch_id' => 'branch-1',
        ]);

        Role::create(['name' => 'student', 'guard_name' => 'student']);

        $admin = Schooladmin::find('admin-1');
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');
    }

    private function register(array $overrides = [])
    {
        return $this->postJson(self::REGISTER, $overrides + [
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => 'jane.doe@gmail.com',
            'specialty_id' => 'spec-1',
            'guardian_id' => 'guardian-1',
            'student_batch_id' => 'batch-1',
            'relationship_id' => 'rel-1',
            'gender_id' => 'gender-1',
            'DOB' => '2008-05-14',
        ]);
    }


    private function student(string $email): string
    {
        $this->register(['email' => $email, 'first_name' => ucfirst(strtok($email, '@')), 'last_name' => 'Test'])->assertCreated();
        return DB::table('students')->where('email', $email)->value('id');
    }

    private function unpaidFees(string $id): void
    {
        DB::table('registration_fees')->insert([
            'id' => "reg-{$id}", 'title' => 'Registration', 'amount' => 10000, 'status' => 'not paid',
            'student_id' => $id, 'school_branch_id' => 'branch-1', 'specialty_id' => 'spec-1',
        ]);
        DB::table('tuition_fees')->insert([
            'id' => "tui-{$id}", 'tution_fee_total' => 50000, 'student_id' => $id,
            'school_branch_id' => 'branch-1', 'specialty_id' => 'spec-1',
        ]);
    }

    private function pay(string $id): void
    {
        DB::table('tuition_fee_transactions')->insert([
            'id' => "tx-{$id}", 'transaction_id' => "TX{$id}", 'amount' => 1000, 'payment_method' => 'cash',
            'school_branch_id' => 'branch-1', 'tuition_id' => "tui-{$id}",
        ]);
    }

    public function test_a_new_student_is_deleted_with_their_unpaid_fees(): void
    {
        $id = $this->student('new@x.com');
        $this->unpaidFees($id);

        $this->deleteJson("/api/v1/student/{$id}")->assertOk();

        $this->assertNull(DB::table('students')->find($id));
        $this->assertSame(0, DB::table('registration_fees')->where('student_id', $id)->count());
        $this->assertSame(0, DB::table('tuition_fees')->where('student_id', $id)->count());
    }

    public function test_a_student_who_paid_fees_cannot_be_deleted(): void
    {
        $id = $this->student('paid@x.com');
        $this->unpaidFees($id);
        $this->pay($id);

        $response = $this->deleteJson("/api/v1/student/{$id}")->assertStatus(409);

        $this->assertStringContainsString('fee payments', json_encode($response->json()));
        $this->assertNotNull(DB::table('students')->find($id));
        $this->assertSame(1, DB::table('tuition_fees')->where('student_id', $id)->count());
    }

    public function test_the_check_lists_who_can_be_deleted_and_why_not(): void
    {
        $fresh = $this->student('fresh@x.com');
        $paid = $this->student('paid@x.com');
        $this->unpaidFees($paid);
        $this->pay($paid);
        DB::table('activation_code_usages')->insert([
            'id' => 'use-1', 'activated_at' => now(), 'expires_at' => now()->addYear(), 'actorable_id' => $paid,
            'actorable_type' => 'App\\Models\\Student', 'school_branch_id' => 'branch-1', 'country_id' => 'c-1', 'activation_code_id' => 'code-1',
        ]);

        $check = $this->postJson('/api/v1/student/delete-check', ['student_ids' => [$fresh, $paid]])->assertOk()->json('data');

        $this->assertSame(1, $check['deletable_count']);
        $this->assertSame(1, $check['blocked_count']);
        $rows = collect($check['students'])->keyBy('id');
        $this->assertTrue($rows[$fresh]['deletable']);
        $this->assertSame(['payments', 'activation'], collect($rows[$paid]['blockers'])->pluck('key')->all());
        $this->assertNotEmpty($check['removes']);
    }

    public function test_bulk_delete_stops_when_any_student_has_history(): void
    {
        $fresh = $this->student('fresh@x.com');
        $paid = $this->student('paid@x.com');
        $this->unpaidFees($paid);
        $this->pay($paid);

        $this->postJson('/api/v1/student/bulk-delete', ['studentIds' => [['student_id' => $fresh], ['student_id' => $paid]]])
            ->assertStatus(409);
        $this->assertSame(2, DB::table('students')->whereIn('id', [$fresh, $paid])->count());

        $this->postJson('/api/v1/student/bulk-delete', ['studentIds' => [['student_id' => $fresh]]])->assertOk();
        $this->assertNull(DB::table('students')->find($fresh));
    }
}
