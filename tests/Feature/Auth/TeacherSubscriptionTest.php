<?php

namespace Tests\Feature\Auth;

use App\Mail\SendOtpMail;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\ActivatesTeachers;
use Tests\TestCase;

/**
 * A teacher needs an active account activation to sign in and to use any
 * teacher route; the app shows the activation in its settings.
 */
class TeacherSubscriptionTest extends TestCase
{
    use ActivatesTeachers;
    use RefreshDatabase;

    private const PASSWORD = 'secret-password';

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('teachers')->insert([
            'id' => 'teacher-1', 'name' => 'Jane Teacher', 'first_name' => 'Jane', 'last_name' => 'Teacher',
            'email' => 'jane@school.test', 'password' => Hash::make(self::PASSWORD), 'username' => 'jane',
            'school_branch_id' => 'branch-1', 'gender_id' => 'g',
        ]);
    }

    private function token(): string
    {
        return Teacher::find('teacher-1')->createToken('teacherToken')->plainTextToken;
    }

    private function login()
    {
        Mail::fake();
        return $this->postJson('/api/v1/auth/teacher/login', ['email' => 'jane@school.test', 'password' => self::PASSWORD]);
    }

    public function test_a_teacher_never_activated_cannot_sign_in(): void
    {
        $this->login()
            ->assertStatus(403)
            ->assertJsonPath('message', 'SUBSCRIPTION_INACTIVE')
            ->assertJsonPath('errors.title', 'Account Not Activated');

        Mail::assertNothingQueued();
    }

    public function test_an_expired_activation_cannot_sign_in(): void
    {
        $this->activateTeacher('teacher-1', activatedAt: now()->subYear(), expiresAt: now()->subDay());

        $this->login()
            ->assertStatus(403)
            ->assertJsonPath('message', 'SUBSCRIPTION_INACTIVE');
        $this->assertStringContainsString('expired', $this->login()->json('errors.description'));
    }

    public function test_an_activation_that_ends_before_the_code_is_entered_is_refused(): void
    {
        $this->activateTeacher('teacher-1');
        $header = $this->login()->assertOk()->json('data.otp_token_header');
        $code = null;
        Mail::assertQueued(SendOtpMail::class, function (SendOtpMail $mail) use (&$code) {
            $code = $mail->otp;
            return true;
        });

        DB::table('activation_code_usages')->update(['expires_at' => now()->subMinute()]);

        $this->postJson('/api/v1/auth/teacher/verify-otp', ['otp' => $code], ['X-OTP-Token' => $header])
            ->assertStatus(403)
            ->assertJsonPath('message', 'SUBSCRIPTION_INACTIVE');
    }

    public function test_every_teacher_route_is_closed_without_an_activation(): void
    {
        $auth = ['Authorization' => 'Bearer ' . $this->token()];

        foreach (['/api/v1/auth/teacher/me', '/api/v1/auth/teacher/subscription', '/api/v1/teacher/notifications'] as $url) {
            $this->getJson($url, $auth)
                ->assertStatus(403)
                ->assertJsonPath('meta.error_code', 'SUBSCRIPTION_INACTIVE')
                ->assertJsonPath('data.subscription.status', 'not_activated');
        }
    }

    public function test_signing_out_and_forgetting_the_phone_still_work(): void
    {
        $auth = ['Authorization' => 'Bearer ' . $this->token()];

        $this->postJson('/api/v1/teacher/devices/unregister', ['token' => 'fcm-token'], $auth)
            ->assertJsonMissingPath('meta.error_code');
        $this->postJson('/api/v1/auth/teacher/logout', [], $auth)->assertOk();
    }

    public function test_an_active_teacher_gets_their_activation_details(): void
    {
        $this->activateTeacher('teacher-1', activatedAt: now()->subDays(10), expiresAt: now()->addDays(30));

        $data = $this->getJson('/api/v1/auth/teacher/subscription', ['Authorization' => 'Bearer ' . $this->token()])
            ->assertOk()
            ->json('data');

        $this->assertTrue($data['active']);
        $this->assertSame('active', $data['status']);
        $this->assertSame(30, $data['days_left']);
        $this->assertNotNull($data['activated_at']);
        $this->assertArrayNotHasKey('code', $data);
    }
}
