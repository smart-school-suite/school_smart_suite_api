<?php

namespace Tests\Feature\Auth;

use App\Mail\SendOtpMail;
use App\Models\Schooladmin;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The student sign-in flow used by the mobile app, end to end:
 * login -> email code -> verify -> /me -> logout, and the password reset flow.
 */
class StudentAuthFlowTest extends TestCase
{
    use \Tests\Concerns\ActivatesStudents;
    use RefreshDatabase;

    private const PASSWORD = 'secret-password';

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('levels')->insert(['id' => 'level-1', 'name' => 'Level 100', 'level' => '100', 'program_name' => 'HND', 'level_type_id' => 'lt-1']);
        DB::table('departments')->insert(['id' => 'dept-1', 'department_name' => 'Engineering', 'school_branch_id' => 'branch-1']);
        DB::table('specialties')->insert([
            'id' => 'spec-1', 'specialty_name' => 'Software Engineering', 'registration_fee' => 0, 'school_fee' => 0,
            'status' => 'active', 'level_id' => 'level-1', 'department_id' => 'dept-1', 'school_branch_id' => 'branch-1',
        ]);
        $this->insertStudent('student-1', 'jane@school.test');

        $this->activateStudents();
    }

    private function insertStudent(string $id, string $email, array $overrides = []): void
    {
        DB::table('students')->insert(array_merge([
            'id' => $id,
            'name' => 'Jane Student',
            'first_name' => 'Jane',
            'last_name' => 'Student',
            'email' => $email,
            'password' => Hash::make(self::PASSWORD),
            'username' => 'jane.' . $id,
            'school_branch_id' => 'branch-1',
            'specialty_id' => 'spec-1',
            'guardian_id' => 'guardian-1',
            'student_batch_id' => 'batch-1',
            'relationship_id' => 'rel-1',
            'student_source_id' => 'source-1',
            'gender_id' => 'gender-1',
        ], $overrides));
    }

    /** Logs in and returns [otp token header, emailed code]. */
    private function login(string $email = 'jane@school.test'): array
    {
        Mail::fake();
        $header = $this->postJson('/api/v1/auth/student/login', ['email' => $email, 'password' => self::PASSWORD])
            ->assertOk()
            ->json('data.otp_token_header');

        $code = null;
        Mail::assertQueued(SendOtpMail::class, function (SendOtpMail $mail) use (&$code) {
            $code = $mail->otp;
            return true;
        });

        return [$header, $code];
    }

    private function signIn(): string
    {
        [$header, $code] = $this->login();
        return $this->postJson('/api/v1/auth/student/verify-otp', ['otp' => $code], ['X-OTP-Token' => $header])
            ->assertOk()
            ->json('data.authToken');
    }

    public function test_full_login_flow_returns_a_token_that_loads_the_student(): void
    {
        $token = $this->signIn();
        $this->assertNotEmpty($token);

        $this->getJson('/api/v1/auth/student/me', ['Authorization' => "Bearer $token"])
            ->assertOk()
            ->assertJsonPath('data.id', 'student-1')
            ->assertJsonPath('data.name', 'Jane Student')
            ->assertJsonPath('data.level.name', 'Level 100')
            ->assertJsonPath('data.department.department_name', 'Engineering')
            ->assertJsonPath('data.schoolbranches.name', 'Main')
            ->assertJsonMissingPath('data.password');
    }

    public function test_verify_otp_returns_only_the_token_like_the_school_admin(): void
    {
        [$header, $code] = $this->login();

        $data = $this->postJson('/api/v1/auth/student/verify-otp', ['otp' => $code], ['X-OTP-Token' => $header])
            ->assertOk()
            ->json('data');

        $this->assertSame(['authToken'], array_keys($data));
    }

    public function test_legacy_otp_header_name_is_still_accepted(): void
    {
        [$header, $code] = $this->login();

        $this->postJson('/api/v1/auth/student/verify-otp', ['otp' => $code], ['OTP-TOKEN-HEADER' => $header])
            ->assertOk();
    }

    public function test_wrong_password_and_wrong_code_are_rejected_with_a_message(): void
    {
        $this->postJson('/api/v1/auth/student/login', ['email' => 'jane@school.test', 'password' => 'not-the-password'])
            ->assertStatus(401)
            ->assertJsonPath('message', 'The password you entered is incorrect.');

        [$header, $code] = $this->login();
        $wrong = $code === '111111' ? '222222' : '111111';
        $this->postJson('/api/v1/auth/student/verify-otp', ['otp' => $wrong], ['X-OTP-Token' => $header])
            ->assertStatus(401)
            ->assertJsonPath('message', 'Invalid or expired OTP token.');
    }

    public function test_a_code_can_only_be_used_once(): void
    {
        [$header, $code] = $this->login();
        $this->postJson('/api/v1/auth/student/verify-otp', ['otp' => $code], ['X-OTP-Token' => $header])->assertOk();
        $this->postJson('/api/v1/auth/student/verify-otp', ['otp' => $code], ['X-OTP-Token' => $header])->assertStatus(401);
    }

    public function test_resend_otp_emails_a_new_code_that_works(): void
    {
        [$header] = $this->login();

        Mail::fake();
        $this->postJson('/api/v1/auth/student/resend-otp', [], ['X-OTP-Token' => $header])->assertOk();
        $newCode = null;
        Mail::assertQueued(SendOtpMail::class, function (SendOtpMail $mail) use (&$newCode) {
            $newCode = $mail->otp;
            return true;
        });

        $this->postJson('/api/v1/auth/student/verify-otp', ['otp' => $newCode], ['X-OTP-Token' => $header])->assertOk();
    }

    public function test_logout_revokes_the_token(): void
    {
        $token = $this->signIn();

        $this->postJson('/api/v1/auth/student/logout', [], ['Authorization' => "Bearer $token"])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/student/me', ['Authorization' => "Bearer $token"])->assertStatus(401);
    }

    public function test_a_deactivated_student_cannot_log_in_or_keep_using_a_token(): void
    {
        $token = $this->signIn();
        DB::table('students')->where('id', 'student-1')->update(['deactivate' => true]);

        $this->getJson('/api/v1/auth/student/me', ['Authorization' => "Bearer $token"])
            ->assertStatus(403);

        $this->postJson('/api/v1/auth/student/login', ['email' => 'jane@school.test', 'password' => self::PASSWORD])
            ->assertStatus(403)
            ->assertJsonPath('message', 'ACCOUNT_DEACTIVATED');
    }

    public function test_password_reset_flow_changes_the_password(): void
    {
        Mail::fake();
        $header = $this->postJson('/api/v1/auth/student/password/reset', ['email' => 'jane@school.test'])
            ->assertOk()
            ->json('data.otp_token_header');

        $code = null;
        Mail::assertQueued(SendOtpMail::class, function (SendOtpMail $mail) use (&$code) {
            $code = $mail->otp;
            // The email states the real expiry and greets the student by name.
            return $mail->expiresInMinutes === (int) config('auth.otp_expiry_minutes', 5)
                && $mail->recipientName === 'Jane Student';
        });

        $resetToken = $this->postJson('/api/v1/auth/student/password/reset/verify-otp', ['otp' => $code], ['X-OTP-Token' => $header])
            ->assertOk()
            ->json('data.reset_token');

        $this->postJson(
            '/api/v1/auth/student/password/reset/update',
            ['new_password' => 'brand-new-password', 'new_password_confirmation' => 'brand-new-password'],
            ['X-PASSWORD-RESET-Token' => $resetToken]
        )->assertOk();

        $this->assertTrue(Hash::check('brand-new-password', Student::find('student-1')->password));

        // The reset token is single use.
        $this->postJson(
            '/api/v1/auth/student/password/reset/update',
            ['new_password' => 'another-password', 'new_password_confirmation' => 'another-password'],
            ['X-PASSWORD-RESET-Token' => $resetToken]
        )->assertStatus(401);
    }

    public function test_change_password_when_signed_in(): void
    {
        $token = $this->signIn();

        $this->postJson('/api/v1/auth/student/password/change', [
            'current_password' => self::PASSWORD,
            'new_password' => 'brand-new-password',
        ], ['Authorization' => "Bearer $token"])->assertOk();

        $this->assertTrue(Hash::check('brand-new-password', Student::find('student-1')->password));
    }

    public function test_a_wrong_current_password_is_refused_without_signing_the_student_out(): void
    {
        $token = $this->signIn();

        $this->postJson('/api/v1/auth/student/password/change', [
            'current_password' => 'not-my-password',
            'new_password' => 'brand-new-password',
        ], ['Authorization' => "Bearer $token"])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Current password is incorrect.');

        $this->assertTrue(Hash::check(self::PASSWORD, Student::find('student-1')->password));
        $this->getJson('/api/v1/auth/student/me', ['Authorization' => "Bearer $token"])->assertOk();
    }

    public function test_changing_the_password_signs_out_other_devices_only(): void
    {
        $other = $this->signIn();
        $token = $this->signIn();
        $this->assertSame(2, Student::find('student-1')->tokens()->count());

        $this->postJson('/api/v1/auth/student/password/change', [
            'current_password' => self::PASSWORD,
            'new_password' => 'brand-new-password',
        ], ['Authorization' => "Bearer $token"])->assertOk();

        $this->assertSame(1, Student::find('student-1')->tokens()->count());
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/student/me', ['Authorization' => "Bearer $token"])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/student/me', ['Authorization' => "Bearer $other"])->assertUnauthorized();
    }

    public function test_the_new_password_must_differ_and_be_long_enough(): void
    {
        $token = $this->signIn();

        $this->postJson('/api/v1/auth/student/password/change', [
            'current_password' => self::PASSWORD,
            'new_password' => self::PASSWORD,
        ], ['Authorization' => "Bearer $token"])->assertStatus(409);

        $this->postJson('/api/v1/auth/student/password/change', [
            'current_password' => self::PASSWORD,
            'new_password' => 'short',
        ], ['Authorization' => "Bearer $token"])->assertStatus(422)->assertJsonValidationErrors('new_password');
    }

    public function test_a_student_token_cannot_register_students(): void
    {
        $token = $this->signIn();

        $this->postJson('/api/v1/auth/student/register', [], ['Authorization' => "Bearer $token"])
            ->assertStatus(401);
        $this->assertSame(1, Student::count());
    }

    public function test_a_school_admin_still_reaches_student_registration(): void
    {
        DB::table('school_admins')->insert([
            'id' => 'admin-1', 'first_name' => 'Fon', 'last_name' => 'Admin', 'name' => 'Fon Admin',
            'email' => 'admin@school.test', 'password' => 'x', 'username' => 'fadmin', 'school_branch_id' => 'branch-1',
        ]);
        Sanctum::actingAs(Schooladmin::find('admin-1'));

        // Passes the admin-only check and reaches validation of the request body.
        $this->postJson('/api/v1/auth/student/register', [])->assertStatus(422);
    }

    public function test_student_profile_endpoint_loads_level_and_department(): void
    {
        $token = $this->signIn();

        $this->getJson('/api/v1/student/student-1/profile', ['Authorization' => "Bearer $token"])
            ->assertOk()
            ->assertJsonPath('data.level.name', 'Level 100')
            ->assertJsonPath('data.department.department_name', 'Engineering');
    }

    public function test_me_returns_the_tuition_balance_and_the_current_avatar(): void
    {
        DB::table('tuition_fees')->insert([
            ['id' => 'fee-1', 'student_id' => 'student-1', 'school_branch_id' => 'branch-1', 'specialty_id' => 'spec-1', 'tution_fee_total' => 150000],
            ['id' => 'fee-2', 'student_id' => 'student-1', 'school_branch_id' => 'branch-1', 'specialty_id' => 'spec-1', 'tution_fee_total' => 50000],
        ]);
        $transaction = ['payment_method' => 'cash', 'school_branch_id' => 'branch-1'];
        DB::table('tuition_fee_transactions')->insert([
            $transaction + ['id' => 'tx-1', 'transaction_id' => 'T1', 'tuition_id' => 'fee-1', 'amount' => 100000],
            $transaction + ['id' => 'tx-2', 'transaction_id' => 'T2', 'tuition_id' => 'fee-1', 'amount' => 25000],
            $transaction + ['id' => 'tx-3', 'transaction_id' => 'T3', 'tuition_id' => 'fee-2', 'amount' => 50000],
        ]);
        $avatar = ['student_id' => 'student-1', 'school_branch_id' => 'branch-1', 'mime_type' => 'image/png', 'size_bytes' => 10];
        DB::table('student_avatars')->insert([
            $avatar + ['id' => 'av-old', 'object_key' => 'avatars/old.png', 'is_current' => false, 'created_at' => now()->subDay()],
            $avatar + ['id' => 'av-new', 'object_key' => 'avatars/new.png', 'is_current' => true, 'created_at' => now()->subHour()],
        ]);

        $token = $this->signIn();

        $this->getJson('/api/v1/auth/student/me', ['Authorization' => "Bearer $token"])
            ->assertOk()
            ->assertJsonPath('data.first_name', 'Jane')
            ->assertJsonPath('data.last_name', 'Student')
            ->assertJsonPath('data.specialty.specialty_name', 'Software Engineering')
            ->assertJsonPath('data.tuition_summary.total', 200000)
            ->assertJsonPath('data.tuition_summary.paid', 175000)
            ->assertJsonPath('data.tuition_summary.owed', 25000)
            ->assertJsonPath('data.tuition_summary.status', 'owing')
            ->assertJsonPath('data.current_avatar.object_key', 'avatars/new.png');
    }

    public function test_me_reports_nothing_owed_without_tuition_records(): void
    {
        $token = $this->signIn();

        $this->getJson('/api/v1/auth/student/me', ['Authorization' => "Bearer $token"])
            ->assertOk()
            ->assertJsonPath('data.tuition_summary.owed', 0)
            ->assertJsonPath('data.tuition_summary.status', 'completed')
            ->assertJsonPath('data.current_avatar', null);
    }
}
