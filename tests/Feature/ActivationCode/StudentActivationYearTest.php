<?php

namespace Tests\Feature\ActivationCode;

use App\Exceptions\AppException;
use App\Models\AcademicYear\SchoolAcademicYear;
use App\Models\Schooladmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A student activation is bought for one school academic year: it ends when
 * that year ends (never more than the code's 365 days), a student is
 * activated once per year, and the year is locked once it has activations.
 */
class StudentActivationYearTest extends TestCase
{
    use RefreshDatabase;

    private const ACTIVATE = '/api/v1/activation-code/student/activate';

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Carbon::setTestNow('2026-12-19 10:00:00');

        DB::table('countries')->insert(['id' => 'cm', 'country' => 'Cameroon', 'code' => 'CM', 'currency' => 'XAF', 'official_language' => 'en']);
        DB::table('schools')->insert(['id' => 'school-1', 'name' => 'School', 'type' => 'private', 'country_id' => 'cm']);
        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('school_admins')->insert(['id' => 'admin-1', 'first_name' => 'A', 'last_name' => 'A', 'name' => 'A', 'email' => 'a@example.com', 'password' => 'x', 'username' => 'a', 'school_branch_id' => 'branch-1']);
        DB::table('activation_code_types')->insert(['id' => 'type-s', 'name' => 'Student', 'price' => 1000, 'status' => 'active', 'type' => 'student', 'country_id' => 'cm']);
        DB::table('system_academic_years')->insert(['id' => 'sys-26', 'name' => '2026/2027', 'year_start' => 2026, 'year_end' => 2027]);
        DB::table('parents')->insert(['id' => 'p-1', 'name' => 'P', 'address' => 'A', 'phone' => '1', 'school_branch_id' => 'branch-1']);
        foreach (['s-1' => 'swe', 's-2' => 'swe', 's-3' => 'none'] as $id => $specialty) {
            DB::table('students')->insert([
                'id' => $id, 'name' => "Student {$id}", 'first_name' => 'S', 'last_name' => $id, 'email' => "{$id}@x.com",
                'password' => 'x', 'username' => $id, 'school_branch_id' => 'branch-1', 'specialty_id' => $specialty, 'guardian_id' => 'p-1',
                'student_batch_id' => 'b', 'relationship_id' => 'r', 'student_source_id' => 'src', 'gender_id' => 'g',
            ]);
        }
        $this->year('year-swe', 'swe', '2026-09-01', '2027-07-31');
        foreach (['C1', 'C2', 'C3', 'C4'] as $code) {
            DB::table('activation_codes')->insert(['id' => "id-{$code}", 'code' => $code, 'price' => 1000, 'duration' => 365, 'expires_at' => '2027-12-01 00:00:00', 'school_branch_id' => 'branch-1', 'country_id' => 'cm', 'activation_code_type_id' => 'type-s']);
        }

        $admin = Schooladmin::find('admin-1');
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function year(string $id, string $specialty, string $start, string $end): void
    {
        DB::table('school_academic_years')->insert(['id' => $id, 'specialty_id' => $specialty, 'school_branch_id' => 'branch-1', 'system_academic_year_id' => 'sys-26', 'start_date' => $start, 'end_date' => $end]);
    }

    private function activate(string $student, string $code)
    {
        return $this->postJson(self::ACTIVATE, ['student_id' => $student, 'activation_code' => $code]);
    }

    public function test_an_activation_lasts_until_the_academic_year_ends(): void
    {
        $this->activate('s-1', 'C1')
            ->assertOk()
            ->assertJsonPath('data.school_academic_year.name', '2026/2027')
            ->assertJsonPath('data.school_academic_year.end_date', '2027-07-31');

        $usage = DB::table('activation_code_usages')->where('actorable_id', 's-1')->first();
        $this->assertSame('year-swe', $usage->school_academic_year_id);
        $this->assertStringStartsWith('2027-07-31 23:59:59', (string) $usage->expires_at);
    }

    public function test_a_long_academic_year_never_buys_more_than_the_codes_duration(): void
    {
        DB::table('school_academic_years')->where('id', 'year-swe')->update(['end_date' => '2027-12-31']);

        $this->activate('s-1', 'C1')->assertOk();

        $this->assertStringStartsWith('2027-12-19', (string) DB::table('activation_code_usages')->where('actorable_id', 's-1')->value('expires_at'));
    }

    public function test_a_student_without_a_running_or_coming_academic_year_cannot_be_activated(): void
    {
        $this->activate('s-3', 'C1')->assertStatus(422)->assertJsonPath('errors.title', 'No Academic Year');
        $this->assertSame(0, DB::table('activation_code_usages')->count(), 'The code is not spent.');
    }

    public function test_a_student_is_activated_once_per_academic_year(): void
    {
        $this->activate('s-1', 'C1')->assertOk();
        // Even if that subscription were cut short, the same year can't be bought twice.
        DB::table('activation_code_usages')->update(['expires_at' => '2026-12-01 00:00:00']);

        $this->activate('s-1', 'C2')->assertStatus(409)->assertJsonPath('errors.title', 'Already Activated');
        $this->assertSame(1, DB::table('activation_code_usages')->count());
    }

    public function test_the_academic_year_is_locked_once_an_account_is_activated_for_it(): void
    {
        $this->putJson('/api/v1/school-academic-year/year-swe/update', ['end_date' => '2027-08-15'])->assertOk();

        $this->activate('s-1', 'C1')->assertOk();

        $this->getJson('/api/v1/school-academic-year/year-swe/update-rules')
            ->assertOk()
            ->assertJsonPath('data.read_only', true)
            ->assertJsonPath('data.dependents.activated_accounts', 1);
        $this->putJson('/api/v1/school-academic-year/year-swe/update', ['end_date' => '2027-09-30'])
            ->assertStatus(409)
            ->assertJsonPath('errors.title', 'Academic Year Is Read-Only');
        $this->assertSame('2027-08-15', substr(DB::table('school_academic_years')->where('id', 'year-swe')->value('end_date'), 0, 10));
    }

    public function test_the_model_refuses_to_move_or_delete_a_year_with_activations_whatever_the_code_path(): void
    {
        $this->year('year-next', 'swe', '2027-09-01', '2028-07-31');
        $this->activate('s-1', 'C1')->assertOk();
        $year = SchoolAcademicYear::find('year-swe');

        try {
            $year->update(['end_date' => '2027-12-31']);
            $this->fail('The end date changed.');
        } catch (AppException $e) {
            $this->assertSame(409, $e->getCode());
        }
        try {
            $year->delete();
            $this->fail('The year was deleted.');
        } catch (AppException $e) {
            $this->assertSame(409, $e->getCode());
        }
        $this->assertTrue(SchoolAcademicYear::whereKey('year-swe')->exists());

        // A year without activations still follows its usual rules.
        SchoolAcademicYear::find('year-next')->delete();
        $this->assertFalse(SchoolAcademicYear::whereKey('year-next')->exists());
    }

    public function test_a_year_with_activations_cannot_be_deleted_through_the_api(): void
    {
        $this->year('year-up', 'swe', '2027-09-01', '2028-07-31');
        DB::table('students')->where('id', 's-2')->update(['school_academic_year_id' => 'year-up']);
        $this->activate('s-2', 'C1')->assertOk()->assertJsonPath('data.school_academic_year.id', 'year-up');

        $this->deleteJson('/api/v1/school-academic-year/year-up/delete')
            ->assertStatus(409)
            ->assertJsonPath('errors.title', 'Academic Years Are Kept');
    }

    public function test_the_preview_and_status_list_show_the_year_and_the_expiry(): void
    {
        $this->getJson('/api/v1/activation-code/student/s-1/activation-preview')
            ->assertOk()
            ->assertJsonPath('data.can_activate', true)
            ->assertJsonPath('data.school_academic_year.name', '2026/2027')
            ->assertJsonPath('data.expires_at', '2027-07-31 23:59:59');

        $this->activate('s-1', 'C1')->assertOk();

        $this->getJson('/api/v1/activation-code/student/s-1/activation-preview')
            ->assertOk()
            ->assertJsonPath('data.can_activate', false)
            ->assertJsonPath('data.history.0.code', 'C1');

        $rows = collect($this->getJson('/api/v1/activation-code/status/student')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame('subscribed', $rows['s-1']['sub_status']);
        $this->assertSame('2027-07-31 23:59:59', $rows['s-1']['expires_at']);
        $this->assertFalse($rows['s-1']['can_activate']);
        $this->assertTrue($rows['s-2']['can_activate']);
        $this->assertFalse($rows['s-3']['can_activate']);

        DB::table('activation_code_usages')->update(['expires_at' => '2026-12-01 00:00:00']);
        $rows = collect($this->getJson('/api/v1/activation-code/status/student')->json('data'))->keyBy('id');
        $this->assertSame('expired', $rows['s-1']['sub_status'], 'Read from the usage, not the stale sub_status column.');
    }

    public function test_a_code_is_redeemed_only_once_even_if_the_check_is_bypassed(): void
    {
        $this->activate('s-1', 'C1')->assertOk();

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        DB::table('activation_code_usages')->insert([
            'id' => 'dup', 'activated_at' => now(), 'expires_at' => now()->addDay(), 'actorable_id' => 's-2',
            'actorable_type' => 'App\\Models\\Student', 'school_branch_id' => 'branch-1', 'country_id' => 'cm', 'activation_code_id' => 'id-C1',
        ]);
    }
}
