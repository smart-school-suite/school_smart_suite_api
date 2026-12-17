<?php

namespace Tests\Feature\ActivationCode;

use App\Models\Schooladmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Buying activation codes and redeeming them. Purchases failed with
 * "Unknown column 'code_type'": codes are linked to their type through
 * activation_code_type_id, and redeeming read status/used columns that do
 * not exist either.
 */
class ActivationCodePurchaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        DB::table('countries')->insert(['id' => 'cm', 'country' => 'Cameroon', 'code' => 'CM', 'currency' => 'XAF', 'official_language' => 'en']);
        DB::table('schools')->insert(['id' => 'school-1', 'name' => 'School', 'type' => 'private', 'country_id' => 'cm']);
        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('school_admins')->insert([
            'id' => 'admin-1', 'first_name' => 'Fon', 'last_name' => 'Nathalie', 'name' => 'Fon Nathalie',
            'email' => 'fon@example.com', 'password' => 'x', 'username' => 'fnathalie', 'school_branch_id' => 'branch-1',
        ]);
        DB::table('payment_method')->insert([
            ['id' => 'pm-1', 'name' => 'MTN MoMo', 'max_deposit' => 1000000, 'max_withdraw' => 1000000, 'status' => 'active', 'country_id' => 'cm', 'category_id' => 'cat'],
            ['id' => 'pm-off', 'name' => 'Old', 'max_deposit' => 1, 'max_withdraw' => 1, 'status' => 'inactive', 'country_id' => 'cm', 'category_id' => 'cat'],
        ]);
        DB::table('activation_code_types')->insert([
            ['id' => 'type-t', 'name' => 'Teacher', 'price' => 2000, 'status' => 'active', 'type' => 'teacher', 'country_id' => 'cm'],
            ['id' => 'type-s', 'name' => 'Student', 'price' => 1000, 'status' => 'active', 'type' => 'student', 'country_id' => 'cm'],
        ]);

        $admin = Schooladmin::find('admin-1');
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');
    }

    private function purchase(array $overrides = [])
    {
        return $this->postJson('/api/v1/activation-code/purchase', $overrides + [
            'payment_method_id' => 'pm-1',
            'teacher_code_count' => 2,
            'student_code_count' => 3,
        ]);
    }

    public function test_purchasing_creates_codes_linked_to_their_type(): void
    {
        $this->purchase()->assertOk()->assertJsonPath('data.total_amount', 7000);

        $this->assertSame(2, DB::table('activation_codes')->where('activation_code_type_id', 'type-t')->count());
        $this->assertSame(3, DB::table('activation_codes')->where('activation_code_type_id', 'type-s')->count());
        $this->assertSame(1000.0, (float) DB::table('activation_codes')->where('activation_code_type_id', 'type-s')->value('price'));

        $types = collect($this->getJson('/api/v1/activation-code/school')->assertOk()->json('data'))->countBy('code_type')->all();
        $this->assertEquals(['teacher' => 2, 'student' => 3], $types);
    }

    public function test_an_inactive_payment_method_is_refused(): void
    {
        $this->purchase(['payment_method_id' => 'pm-off'])->assertStatus(400);
        $this->assertSame(0, DB::table('activation_codes')->count());
    }

    public function test_a_purchased_code_activates_a_student_once_and_only_a_student(): void
    {
        $this->purchase();
        $studentCode = DB::table('activation_codes')->where('activation_code_type_id', 'type-s')->value('code');
        $teacherCode = DB::table('activation_codes')->where('activation_code_type_id', 'type-t')->value('code');

        DB::table('parents')->insert(['id' => 'p-1', 'name' => 'P', 'address' => 'A', 'phone' => '1', 'school_branch_id' => 'branch-1']);
        // A student activation is for the specialty's current academic year.
        DB::table('system_academic_years')->insert(['id' => 'sys-1', 'name' => 'Now', 'year_start' => (int) now()->year, 'year_end' => (int) now()->year + 1]);
        DB::table('school_academic_years')->insert(['id' => 'year-x', 'specialty_id' => 'x', 'school_branch_id' => 'branch-1', 'system_academic_year_id' => 'sys-1', 'start_date' => now()->subMonth()->toDateString(), 'end_date' => now()->addMonths(6)->toDateString()]);
        foreach (['s-1', 's-2'] as $id) {
            DB::table('students')->insert([
                'id' => $id, 'name' => "Student {$id}", 'first_name' => 'S', 'last_name' => $id, 'email' => "{$id}@x.com",
                'password' => 'x', 'username' => $id, 'school_branch_id' => 'branch-1', 'specialty_id' => 'x', 'guardian_id' => 'p-1',
                'student_batch_id' => 'b', 'relationship_id' => 'r', 'student_source_id' => 'src', 'gender_id' => 'g',
            ]);
        }

        $this->postJson('/api/v1/activation-code/student/activate', ['student_id' => 's-1', 'activation_code' => $teacherCode])
            ->assertStatus(422)
            ->assertJsonPath('errors.title', 'Wrong Code Type');

        $this->postJson('/api/v1/activation-code/student/activate', ['student_id' => 's-1', 'activation_code' => $studentCode])->assertOk();
        $this->assertSame('subscribed', DB::table('students')->where('id', 's-1')->value('sub_status'));
        $this->assertSame(1, DB::table('activation_code_usages')->where('actorable_id', 's-1')->count());

        $this->postJson('/api/v1/activation-code/student/activate', ['student_id' => 's-2', 'activation_code' => $studentCode])
            ->assertStatus(409)
            ->assertJsonPath('errors.title', 'Code Already Used');
    }

    public function test_a_purchased_code_activates_a_teacher(): void
    {
        $this->purchase();
        $teacherCode = DB::table('activation_codes')->where('activation_code_type_id', 'type-t')->value('code');
        DB::table('teachers')->insert([
            'id' => 't-1', 'name' => 'Ada Lovelace', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@x.com',
            'password' => 'x', 'username' => 'alovelace', 'school_branch_id' => 'branch-1', 'gender_id' => 'g',
        ]);

        $this->postJson('/api/v1/activation-code/teacher/activate', ['teacher_id' => 't-1', 'activation_code' => $teacherCode])->assertOk();
        $this->assertSame(1, DB::table('activation_code_usages')->where('actorable_id', 't-1')->count());
    }

    private function teacher(string $id): void
    {
        DB::table('teachers')->insert([
            'id' => $id, 'name' => "Teacher {$id}", 'first_name' => 'T', 'last_name' => $id, 'email' => "{$id}@x.com",
            'password' => 'x', 'username' => $id, 'school_branch_id' => 'branch-1', 'gender_id' => 'g',
        ]);
    }

    public function test_a_teacher_activation_lasts_365_days_from_the_day_it_is_redeemed(): void
    {
        Carbon::setTestNow('2027-03-15 09:30:00');
        $this->purchase();
        [$first, $second] = DB::table('activation_codes')->where('activation_code_type_id', 'type-t')->pluck('code')->all();
        $this->teacher('t-1');

        $this->getJson('/api/v1/activation-code/teacher/t-1/activation-preview')->assertOk()
            ->assertJsonPath('data.can_activate', true)
            ->assertJsonPath('data.duration_days', 365)
            ->assertJsonPath('data.expires_at', '2028-03-14 09:30:00');

        $this->postJson('/api/v1/activation-code/teacher/activate', ['teacher_id' => 't-1', 'activation_code' => $first])->assertOk();
        $this->assertSame('2028-03-14 09:30:00', (string) DB::table('activation_code_usages')->where('actorable_id', 't-1')->value('expires_at'));

        // Still subscribed: a second code is refused and stays unused.
        $this->postJson('/api/v1/activation-code/teacher/activate', ['teacher_id' => 't-1', 'activation_code' => $second])
            ->assertStatus(409)->assertJsonPath('errors.title', 'Already Subscribed');
        $preview = $this->getJson('/api/v1/activation-code/teacher/t-1/activation-preview')->assertOk();
        $preview->assertJsonPath('data.can_activate', false)->assertJsonPath('data.expires_at', null);
        $this->assertCount(1, $preview->json('data.history'));

        $row = collect($this->getJson('/api/v1/activation-code/status/teacher')->assertOk()->json('data'))->firstWhere('id', 't-1');
        $this->assertSame('subscribed', $row['sub_status']);
        $this->assertSame($first, $row['activation_code']);
        $this->assertFalse($row['can_activate']);

        // A year later it has expired and a new (still valid) code works again.
        DB::table('activation_codes')->where('code', $second)->update(['expires_at' => '2029-01-01 00:00:00']);
        Carbon::setTestNow('2028-03-15 10:00:00');
        $row = collect($this->getJson('/api/v1/activation-code/status/teacher')->json('data'))->firstWhere('id', 't-1');
        $this->assertSame('expired', $row['sub_status']);
        $this->postJson('/api/v1/activation-code/teacher/activate', ['teacher_id' => 't-1', 'activation_code' => $second])->assertOk();
        Carbon::setTestNow();
    }

    public function test_codes_keep_their_purchase_and_show_who_used_them(): void
    {
        $this->purchase();
        $this->purchase(['teacher_code_count' => 1, 'student_code_count' => 0]);
        $this->assertSame(0, DB::table('activation_codes')->whereNull('school_transaction_id')->count());

        $transactions = $this->getJson('/api/v1/activation-code-transaction')->assertOk()->json('data');
        $this->assertCount(2, $transactions);
        $big = collect($transactions)->firstWhere('codes_count', 5);
        $this->assertSame(2, $big['teacher_codes']);
        $this->assertSame(3, $big['student_codes']);
        $this->assertEquals(4000, $big['teacher_amount']);
        $this->assertEquals(3000, $big['student_amount']);

        $teacherCode = DB::table('activation_codes')->where('school_transaction_id', $big['id'])->where('activation_code_type_id', 'type-t')->value('code');
        $this->teacher('t-1');
        $this->postJson('/api/v1/activation-code/teacher/activate', ['teacher_id' => 't-1', 'activation_code' => $teacherCode])->assertOk();

        $details = $this->getJson("/api/v1/activation-code-transaction/{$big['id']}")->assertOk();
        $details->assertJsonPath('data.used_codes', 1);
        $this->assertCount(5, $details->json('data.codes'));
        $this->assertSame('used', collect($details->json('data.codes'))->firstWhere('code', $teacherCode)['used_status']);
        $this->getJson('/api/v1/activation-code-transaction/missing')->assertStatus(404);

        $code = collect($this->getJson('/api/v1/activation-code/school')->json('data'))->firstWhere('code', $teacherCode);
        $this->assertSame($big['transaction_id'], $code['transaction']['transaction_id']);
        $this->assertSame('teacher', $code['usage']['account_type']);
        $this->assertSame('Teacher t-1', $code['usage']['name']);
        $this->assertSame('active', $code['usage']['status']);
    }
}
