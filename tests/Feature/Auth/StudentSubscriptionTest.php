<?php

namespace Tests\Feature\Auth;

use App\Mail\SendOtpMail;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\ActivatesStudents;
use Tests\TestCase;

/**
 * A student needs an active account activation to sign in and to use any
 * student route; the app shows the activation in its settings.
 */
class StudentSubscriptionTest extends TestCase
{
    use ActivatesStudents;
    use RefreshDatabase;

    private const PASSWORD = 'secret-password';

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('system_academic_years')->insert(['id' => 'sys-26', 'name' => '2026/2027', 'year_start' => 2026, 'year_end' => 2027]);
        DB::table('school_academic_years')->insert(['id' => 'sy-1', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'specialty_id' => 'spec-1', 'system_academic_year_id' => 'sys-26', 'school_branch_id' => 'branch-1']);
        DB::table('students')->insert([
            'id' => 'student-1', 'name' => 'Jane Student', 'first_name' => 'Jane', 'last_name' => 'Student',
            'email' => 'jane@school.test', 'password' => Hash::make(self::PASSWORD), 'username' => 'jane',
            'school_branch_id' => 'branch-1', 'specialty_id' => 'spec-1', 'guardian_id' => 'g', 'student_batch_id' => 'b',
            'relationship_id' => 'r', 'student_source_id' => 's', 'gender_id' => 'g',
        ]);
    }

    private function token(): string
    {
        return Student::find('student-1')->createToken('studentToken')->plainTextToken;
    }

    private function login()
    {
        Mail::fake();
        return $this->postJson('/api/v1/auth/student/login', ['email' => 'jane@school.test', 'password' => self::PASSWORD]);
    }

    public function test_a_student_never_activated_cannot_sign_in(): void
    {
        $this->login()
            ->assertStatus(403)
            ->assertJsonPath('message', 'SUBSCRIPTION_INACTIVE')
            ->assertJsonPath('errors.title', 'Account Not Activated');

        Mail::assertNothingQueued();
    }

    public function test_an_expired_activation_cannot_sign_in(): void
    {
        $this->activateStudent('student-1', activatedAt: now()->subYear(), expiresAt: now()->subDay());

        $this->login()
            ->assertStatus(403)
            ->assertJsonPath('message', 'SUBSCRIPTION_INACTIVE');
        $this->assertStringContainsString('expired', $this->login()->json('errors.description'));
    }

    public function test_an_activation_that_ends_before_the_code_is_entered_is_refused(): void
    {
        $this->activateStudent('student-1');
        $header = $this->login()->assertOk()->json('data.otp_token_header');
        $code = null;
        Mail::assertQueued(SendOtpMail::class, function (SendOtpMail $mail) use (&$code) {
            $code = $mail->otp;
            return true;
        });

        DB::table('activation_code_usages')->update(['expires_at' => now()->subMinute()]);

        $this->postJson('/api/v1/auth/student/verify-otp', ['otp' => $code], ['X-OTP-Token' => $header])
            ->assertStatus(403)
            ->assertJsonPath('message', 'SUBSCRIPTION_INACTIVE');
    }

    public function test_every_student_route_is_closed_without_an_activation(): void
    {
        $auth = ['Authorization' => 'Bearer ' . $this->token()];

        foreach (['/api/v1/auth/student/me', '/api/v1/auth/student/subscription', '/api/v1/student/notifications'] as $url) {
            $this->getJson($url, $auth)
                ->assertStatus(403)
                ->assertJsonPath('meta.error_code', 'SUBSCRIPTION_INACTIVE')
                ->assertJsonPath('data.subscription.status', 'not_activated');
        }
    }

    public function test_signing_out_and_forgetting_the_phone_still_work(): void
    {
        $auth = ['Authorization' => 'Bearer ' . $this->token()];

        $this->postJson('/api/v1/student/devices/unregister', ['token' => 'fcm-token'], $auth)
            ->assertJsonMissingPath('meta.error_code');
        $this->postJson('/api/v1/auth/student/logout', [], $auth)->assertOk();
    }

    public function test_an_active_student_gets_their_activation_details(): void
    {
        $this->activateStudent('student-1', activatedAt: now()->subDays(10), expiresAt: now()->addDays(30));
        DB::table('activation_code_usages')->update(['school_academic_year_id' => 'sy-1']);

        $data = $this->getJson('/api/v1/auth/student/subscription', ['Authorization' => 'Bearer ' . $this->token()])
            ->assertOk()
            ->json('data');

        $this->assertTrue($data['active']);
        $this->assertSame('active', $data['status']);
        $this->assertSame(30, $data['days_left']);
        $this->assertSame('2026/2027', $data['academic_year']);
        $this->assertNotNull($data['activated_at']);
        $this->assertArrayNotHasKey('code', $data);
    }

}
