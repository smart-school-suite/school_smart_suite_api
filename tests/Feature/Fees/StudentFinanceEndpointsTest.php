<?php

namespace Tests\Feature\Fees;

use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * What the student app's finance pages read: registration fees, additional
 * fees by status and the merged transaction history, each for the signed-in
 * student only.
 */
class StudentFinanceEndpointsTest extends TestCase
{
    use \Tests\Concerns\ActivatesStudents;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        foreach ([100 => 'swe-1', 200 => 'swe-2'] as $level => $id) {
            DB::table('levels')->insert(['id' => "lvl-$level", 'name' => "Level $level", 'level' => $level, 'program_name' => "l$level", 'level_type_id' => 't']);
            DB::table('specialties')->insert(['id' => $id, 'specialty_name' => 'Software Engineering', 'registration_fee' => 25000, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'd', 'level_id' => "lvl-$level"]);
        }
        foreach (['stu-1' => 'Jane Student', 'stu-2' => 'Other Student'] as $id => $name) {
            DB::table('students')->insert(['id' => $id, 'name' => $name, 'first_name' => $id, 'last_name' => 'L', 'email' => "$id@example.com", 'password' => 'x', 'username' => $id, 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe-2', 'guardian_id' => 'g', 'student_batch_id' => 'b', 'gender_id' => 'g', 'relationship_id' => 'r', 'student_source_id' => 's']);
        }

        DB::table('registration_fees')->insert([
            ['id' => 'reg-100', 'title' => 'Registration Fees', 'amount' => 25000, 'status' => 'paid', 'student_id' => 'stu-1', 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe-1', 'created_at' => '2025-08-24 09:00:00', 'updated_at' => '2025-09-08 09:00:00'],
            ['id' => 'reg-200', 'title' => 'Registration Fees', 'amount' => 25000, 'status' => 'not paid', 'student_id' => 'stu-1', 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe-2', 'created_at' => '2026-08-19 09:00:00', 'updated_at' => '2026-08-19 09:00:00'],
            ['id' => 'reg-other', 'title' => 'Registration Fees', 'amount' => 25000, 'status' => 'paid', 'student_id' => 'stu-2', 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe-2', 'created_at' => '2026-08-19 09:00:00', 'updated_at' => '2026-08-19 09:00:00'],
        ]);
        DB::table('registration_fee_transactions')->insert([
            ['id' => 'rt-1', 'transaction_id' => 'REG-1', 'amount' => 10000, 'payment_method' => 'cash', 'registrationfee_id' => 'reg-100', 'school_branch_id' => 'branch-1', 'created_at' => '2025-09-01 09:00:00', 'updated_at' => '2025-09-01 09:00:00'],
            ['id' => 'rt-2', 'transaction_id' => 'REG-2', 'amount' => 15000, 'payment_method' => 'bank_transfer', 'registrationfee_id' => 'reg-100', 'school_branch_id' => 'branch-1', 'created_at' => '2025-09-08 09:00:00', 'updated_at' => '2025-09-08 09:00:00'],
            ['id' => 'rt-other', 'transaction_id' => 'REG-9', 'amount' => 25000, 'payment_method' => 'cash', 'registrationfee_id' => 'reg-other', 'school_branch_id' => 'branch-1', 'created_at' => '2026-08-20 09:00:00', 'updated_at' => '2026-08-20 09:00:00'],
        ]);

        DB::table('additional_fee_categories')->insert(['id' => 'cat-lab', 'title' => 'Laboratory Fee', 'status' => 'active', 'school_branch_id' => 'branch-1']);
        DB::table('additional_fees')->insert([
            ['id' => 'add-1', 'reason' => 'Chemistry lab', 'amount' => 15000, 'status' => 'paid', 'due_date' => '2026-10-01', 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe-2', 'additionalfee_category_id' => 'cat-lab', 'student_id' => 'stu-1'],
            ['id' => 'add-2', 'reason' => 'Physics lab', 'amount' => 5000, 'status' => 'unpaid', 'due_date' => '2027-01-10', 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe-2', 'additionalfee_category_id' => 'cat-lab', 'student_id' => 'stu-1'],
            ['id' => 'add-other', 'reason' => 'Lab', 'amount' => 5000, 'status' => 'unpaid', 'due_date' => '2027-01-10', 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe-2', 'additionalfee_category_id' => 'cat-lab', 'student_id' => 'stu-2'],
        ]);
        DB::table('additional_fee_transactions')->insert(['id' => 'at-1', 'transaction_id' => 'ADD-1', 'amount' => 15000, 'payment_method' => 'cash', 'fee_id' => 'add-1', 'school_branch_id' => 'branch-1', 'created_at' => '2026-09-20 09:00:00', 'updated_at' => '2026-09-20 09:00:00']);

        $this->activateStudents();
    }

    private function asStudent(string $id = 'stu-1')
    {
        $student = Student::find($id);
        Sanctum::actingAs($student);
        return $this->actingAs($student, 'student');
    }

    public function test_a_student_gets_their_registration_fees_with_payments(): void
    {
        $rows = $this->asStudent()->getJson('/api/v1/registration-fees/student/registration-fees')->assertOk()->json('data');

        $this->assertSame(['reg-200', 'reg-100'], array_column($rows, 'id'));
        [$level200, $level100] = $rows;
        $this->assertSame(['not paid', 'Level 200', 200, 'Software Engineering'], [$level200['status'], $level200['level_name'], $level200['level_number'], $level200['specialty_name']]);
        $this->assertEquals(0, $level200['amount_paid']);
        $this->assertNull($level200['paid_at']);
        $this->assertEquals([25000, 25000], [$level100['amount'], $level100['amount_paid']]);
        $this->assertStringStartsWith('2025-09-08', $level100['paid_at']);
    }

    public function test_a_student_with_no_registration_fees_gets_an_empty_list(): void
    {
        DB::table('registration_fees')->where('student_id', 'stu-1')->delete();
        $this->assertSame([], $this->asStudent()->getJson('/api/v1/registration-fees/student/registration-fees')->assertOk()->json('data'));
    }

    public function test_a_student_gets_their_additional_fees_by_status(): void
    {
        $unpaid = $this->asStudent()->getJson('/api/v1/additional-fees/student/additional-fees/status/unpaid')->assertOk()->json('data');
        $this->assertSame(['add-2'], array_column($unpaid, 'id'));
        $this->assertSame('Laboratory Fee', $unpaid[0]['fee_category']['title']);

        $paid = $this->asStudent()->getJson('/api/v1/additional-fees/student/additional-fees/status/paid')->assertOk()->json('data');
        $this->assertSame(['add-1'], array_column($paid, 'id'));

        $this->assertSame([], $this->asStudent()->getJson('/api/v1/additional-fees/student/additional-fees/status/due')->assertOk()->json('data'));
    }

    public function test_a_student_gets_all_their_payments_newest_first(): void
    {
        $rows = $this->asStudent()->getJson('/api/v1/tuition-fee/student/transactions')->assertOk()->json('data');

        $this->assertSame(['ADD-1', 'REG-2', 'REG-1'], array_column($rows, 'transaction_id'));
        $this->assertSame(['Laboratory Fee', 'Registration Fee', 'Registration Fee'], array_column($rows, 'payment_title'));
        $this->assertSame('Jane Student', $rows[0]['payer_name']);
    }
}
