<?php

namespace Tests\Feature\AdditionalFee;

use App\Models\Schooladmin;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** An additional fee category's details: what was billed under it, paid and still owed. */
class AdditionalFeeCategoryDetailsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        (new RoleSeeder())->run();
        DB::table('school_branches')->insert([
            ['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN'],
            ['id' => 'branch-2', 'school_id' => 'school-1', 'name' => 'Annex', 'abbreviation' => 'AN'],
        ]);
        DB::table('school_admins')->insert([
            'id' => 'admin-1', 'first_name' => 'Fon', 'last_name' => 'Nathalie', 'name' => 'Fon Nathalie',
            'email' => 'fon@example.com', 'password' => 'x', 'username' => 'fnathalie', 'school_branch_id' => 'branch-1',
        ]);
        DB::table('additional_fee_categories')->insert([
            ['id' => 'cat-lab', 'title' => 'Laboratory', 'status' => 'active', 'school_branch_id' => 'branch-1'],
            ['id' => 'cat-free', 'title' => 'Library', 'status' => 'active', 'school_branch_id' => 'branch-1'],
            ['id' => 'cat-other', 'title' => 'Sports', 'status' => 'active', 'school_branch_id' => 'branch-2'],
        ]);
        // Students and specialties are not what these tests are about: their rows are left out.
        Schema::disableForeignKeyConstraints();
        $fees = [
            // id, student, amount, status, paid, due in days, billed days ago
            ['fee-1', 'stu-1', 5000, 'paid', [5000], 30, 3],
            ['fee-2', 'stu-2', 5000, 'partially_paid', [1500, 1000], 30, 2],
            ['fee-3', 'stu-1', 2000, 'unpaid', [], -5, 1],
            ['fee-4', 'stu-3', 2000, 'due', [], -10, 0],
        ];
        foreach ($fees as [$id, $student, $amount, $status, $payments, $due, $ago]) {
            DB::table('additional_fees')->insert([
                'id' => $id, 'reason' => "Lab $id", 'amount' => $amount, 'status' => $status, 'school_branch_id' => 'branch-1',
                'specialty_id' => 'swe-1', 'student_id' => $student, 'additionalfee_category_id' => 'cat-lab',
                'due_date' => now()->addDays($due)->toDateString(), 'created_at' => now()->subDays($ago), 'updated_at' => now(),
            ]);
            foreach ($payments as $i => $paid) {
                DB::table('additional_fee_transactions')->insert([
                    'id' => "$id-t$i", 'transaction_id' => "TX-$id-$i", 'amount' => $paid, 'payment_method' => 'cash',
                    'fee_id' => $id, 'school_branch_id' => 'branch-1', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        Schema::enableForeignKeyConstraints();
        $admin = Schooladmin::find('admin-1');
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');
    }

    public function test_details_sum_what_was_billed_paid_and_owed(): void
    {
        $data = $this->getJson('/api/v1/additional-fee-category/cat-lab')->assertOk()->json('data');
        $overview = $data['overview'];

        $this->assertSame('Laboratory', $data['title']);
        $this->assertSame(4, $overview['fees_count']);
        $this->assertSame(3, $overview['students_count']);
        $this->assertSame(['paid' => 1, 'partially_paid' => 1, 'unpaid' => 1, 'due' => 1], $overview['by_status']);
        $this->assertEquals(14000, $overview['amount_billed']);
        $this->assertEquals(7500, $overview['amount_paid']);
        $this->assertEquals(6500, $overview['amount_outstanding']);
        $this->assertSame(2, $overview['overdue_count']);
        $this->assertSame(['fee-4', 'fee-3', 'fee-2', 'fee-1'], array_column($overview['latest'], 'id'));
        $this->assertEquals(2500, $overview['latest'][2]['amount_paid']);
    }

    public function test_an_unused_category_has_nothing_billed(): void
    {
        $overview = $this->getJson('/api/v1/additional-fee-category/cat-free')->assertOk()->json('data.overview');

        $this->assertSame(0, $overview['fees_count']);
        $this->assertEquals(0, $overview['amount_billed']);
        $this->assertNull($overview['last_billed_at']);
        $this->assertSame([], $overview['latest']);
    }

    public function test_a_category_of_another_branch_is_not_found(): void
    {
        $this->getJson('/api/v1/additional-fee-category/cat-other')->assertNotFound();
    }
}
