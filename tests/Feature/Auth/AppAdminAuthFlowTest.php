<?php

namespace Tests\Feature\Auth;

use App\Mail\SendOtpMail;
use App\Mail\SendPasswordMail;
use App\Models\AppAdmin;
use App\Models\Schooladmin;
use App\Models\Student;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** The app admin (platform administrator) sign-in, password and registration endpoints. */
class AppAdminAuthFlowTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/auth/app-admin';
    private const PASSWORD = 'secret-password';

    private AppAdmin $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->admin = AppAdmin::create([
            'name' => 'Ada Admin', 'email' => 'ada@app.test', 'phone_number' => '600000000',
            'password' => Hash::make(self::PASSWORD),
        ]);
    }

    /** Posts to a route that emails a code; returns [otp token, code]. */
    private function requestCode(string $path, array $body): array
    {
        Mail::fake();
        $header = $this->postJson(self::URL . $path, $body)->assertOk()->json('data.otp_token_header');

        return [$header, $this->emailedCode()];
    }

    private function emailedCode(): string
    {
        $code = null;
        Mail::assertQueued(SendOtpMail::class, function (SendOtpMail $mail) use (&$code) {
            $code = $mail->otp;
            return $mail->hasTo('ada@app.test') && $mail->recipientName === 'Ada Admin';
        });
        return $code;
    }

    private function login(): array
    {
        return $this->requestCode('/login', ['email' => 'ada@app.test', 'password' => self::PASSWORD]);
    }

    private function signIn(): string
    {
        [$header, $code] = $this->login();
        return $this->postJson(self::URL . '/verify-otp', ['otp' => $code], ['X-OTP-Token' => $header])
            ->assertOk()
            ->json('data.authToken');
    }

    private function as(string $token): array
    {
        $this->app['auth']->forgetGuards();
        return ['Authorization' => "Bearer $token"];
    }

    public function test_login_flow_returns_a_token_that_loads_the_admin(): void
    {
        $token = $this->signIn();

        $this->getJson(self::URL . '/me', $this->as($token))
            ->assertOk()
            ->assertJsonPath('data.authAppAdmin.id', $this->admin->id)
            ->assertJsonPath('data.authAppAdmin.email', 'ada@app.test')
            ->assertJsonMissingPath('data.authAppAdmin.password');
    }

    public function test_wrong_credentials_and_codes_are_rejected(): void
    {
        $this->postJson(self::URL . '/login', ['email' => 'no@app.test', 'password' => self::PASSWORD])->assertStatus(401);
        $this->postJson(self::URL . '/login', ['email' => 'ada@app.test', 'password' => 'wrong-password'])->assertStatus(401);

        [$header, $code] = $this->login();
        $wrong = $code === '111111' ? '222222' : '111111';
        $this->postJson(self::URL . '/verify-otp', ['otp' => $wrong], ['X-OTP-Token' => $header])->assertStatus(401);
        $this->postJson(self::URL . '/verify-otp', ['otp' => $code])->assertStatus(400);

        $this->travel(6)->minutes();
        $this->postJson(self::URL . '/verify-otp', ['otp' => $code], ['X-OTP-Token' => $header])->assertStatus(401);
    }

    public function test_a_code_works_once(): void
    {
        [$header, $code] = $this->login();
        $this->postJson(self::URL . '/verify-otp', ['otp' => $code], ['X-OTP-Token' => $header])->assertOk();
        $this->postJson(self::URL . '/verify-otp', ['otp' => $code], ['X-OTP-Token' => $header])->assertStatus(401);
    }

    public function test_guessing_codes_is_rate_limited(): void
    {
        [$header] = $this->login();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson(self::URL . '/verify-otp', ['otp' => '000000'], ['X-OTP-Token' => $header])->assertStatus(401);
        }
        $this->postJson(self::URL . '/verify-otp', ['otp' => '000000'], ['X-OTP-Token' => $header])->assertStatus(429);
    }

    public function test_resend_emails_a_new_code_that_works(): void
    {
        [$header] = $this->login();

        Mail::fake();
        $this->postJson(self::URL . '/resend-otp', [], ['X-OTP-Token' => $header])->assertOk();

        $this->postJson(self::URL . '/verify-otp', ['otp' => $this->emailedCode()], ['X-OTP-Token' => $header])->assertOk();
        $this->postJson(self::URL . '/resend-otp')->assertStatus(400);
    }

    public function test_logout_revokes_the_token(): void
    {
        $token = $this->signIn();
        $this->postJson(self::URL . '/logout', [], $this->as($token))->assertOk();
        $this->getJson(self::URL . '/me', $this->as($token))->assertStatus(401);
    }

    public function test_password_reset_changes_the_password_and_signs_out(): void
    {
        $token = $this->signIn();
        [$header, $code] = $this->requestCode('/password/reset', ['email' => 'ada@app.test']);

        $reset = $this->postJson(self::URL . '/password/reset/verify-otp', ['otp' => $code], ['X-OTP-Token' => $header])
            ->assertOk()
            ->json('data.reset_token');

        $body = ['new_password' => 'brand-new-password', 'new_password_confirmation' => 'brand-new-password'];
        $this->postJson(self::URL . '/password/reset/update', $body)->assertStatus(400);
        $this->postJson(self::URL . '/password/reset/update', $body, ['X-PASSWORD-RESET-Token' => $reset])->assertOk();

        $this->assertTrue(Hash::check('brand-new-password', $this->admin->fresh()->password));
        $this->getJson(self::URL . '/me', $this->as($token))->assertStatus(401);
        // Single use.
        $this->postJson(self::URL . '/password/reset/update', $body, ['X-PASSWORD-RESET-Token' => $reset])->assertStatus(401);
    }

    public function test_change_password_signs_out_other_devices_only(): void
    {
        $other = $this->signIn();
        $token = $this->signIn();
        $change = fn (string $current, string $new) => $this->postJson(
            self::URL . '/password/change',
            ['current_password' => $current, 'new_password' => $new],
            $this->as($token)
        );

        $change('not-my-password', 'brand-new-password')->assertStatus(422);
        $change(self::PASSWORD, self::PASSWORD)->assertStatus(409);
        $change(self::PASSWORD, 'brand-new-password')->assertOk();

        $this->assertTrue(Hash::check('brand-new-password', $this->admin->fresh()->password));
        $this->getJson(self::URL . '/me', $this->as($token))->assertOk();
        $this->getJson(self::URL . '/me', $this->as($other))->assertStatus(401);
    }

    public function test_an_app_admin_can_register_another_who_can_sign_in(): void
    {
        $token = $this->signIn();
        Mail::fake();
        $body = ['name' => 'Ben Admin', 'email' => 'ben@app.test', 'phone_number' => '611111111'];

        $this->postJson(self::URL . '/register', $body, $this->as($token))
            ->assertOk()
            ->assertJsonPath('data.email', 'ben@app.test')
            ->assertJsonMissingPath('data.password');
        $this->postJson(self::URL . '/register', $body, $this->as($token))->assertStatus(409);

        $this->assertTrue(AppAdmin::firstWhere('email', 'ben@app.test')->hasRole('appAdmin'));

        $password = null;
        Mail::assertSent(SendPasswordMail::class, function (SendPasswordMail $mail) use (&$password) {
            $password = $mail->content()->with['password'];
            return $mail->hasTo('ben@app.test');
        });
        $this->postJson(self::URL . '/login', ['email' => 'ben@app.test', 'password' => $password])->assertOk();
    }

    public function test_only_app_admins_reach_the_app_admin_routes(): void
    {
        $user = ['first_name' => 'Fon', 'last_name' => 'User', 'name' => 'Fon User', 'password' => 'x', 'school_branch_id' => 'branch-1'];
        DB::table('school_admins')->insert($user + ['id' => 'school-admin-1', 'email' => 'fon@school.test', 'username' => 'fon']);
        DB::table('students')->insert($user + [
            'id' => 'student-1', 'email' => 'stu@school.test', 'username' => 'stu', 'specialty_id' => 's', 'guardian_id' => 'g',
            'student_batch_id' => 'b', 'relationship_id' => 'r', 'student_source_id' => 's', 'gender_id' => 'g',
        ]);
        $tokens = [
            Schooladmin::find('school-admin-1')->createToken('t')->plainTextToken,
            Student::find('student-1')->createToken('t')->plainTextToken,
            'not-a-token',
        ];

        $id = $this->admin->id;
        foreach ($tokens as $token) {
            $this->getJson(self::URL . '/me', $this->as($token))->assertStatus(401);
            $this->postJson(self::URL . '/register', [], $this->as($token))->assertStatus(401);
            $this->getJson('/api/v1/app-admin/admins', $this->as($token))->assertStatus(401);
            $this->putJson("/api/v1/app-admin/admins/$id", ['password' => 'taken-over'], $this->as($token))->assertStatus(401);
            $this->deleteJson("/api/v1/app-admin/admins/$id", [], $this->as($token))->assertStatus(401);
        }

        $this->getJson('/api/v1/app-admin/admins', $this->as($this->signIn()))->assertOk();
    }

    public function test_the_command_creates_the_first_admin(): void
    {
        Mail::fake();
        $this->artisan('app-admin:create', ['name' => 'Root', 'email' => 'root@app.test', 'phone_number' => '6'])->assertSuccessful();
        $this->assertTrue(AppAdmin::firstWhere('email', 'root@app.test')->hasRole('appSuperAdmin'));
        Mail::assertSent(SendPasswordMail::class, fn (SendPasswordMail $mail) => $mail->hasTo('root@app.test'));

        $this->artisan('app-admin:create', ['name' => 'Root', 'email' => 'root@app.test', 'phone_number' => '6'])->assertFailed();
        $this->artisan('app-admin:create', ['name' => 'Root', 'email' => 'not-an-email', 'phone_number' => '6'])->assertFailed();
    }

    public function test_admins_created_before_the_model_rename_keep_their_role_and_token(): void
    {
        $this->admin->assignRole('appAdmin');
        $token = $this->signIn();
        $migration = require database_path('migrations/00_system/2026_12_27_090000_rename_edumanageadmin_morph_type_to_app_admin.php');

        $migration->down();
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_type' => 'App\\Models\\Edumanageadmin']);
        $this->assertFalse(AppAdmin::find($this->admin->id)->hasRole('appAdmin'));

        $migration->up();
        $this->assertTrue(AppAdmin::find($this->admin->id)->hasRole('appAdmin'));
        $this->getJson(self::URL . '/me', $this->as($token))->assertOk();
    }
}
