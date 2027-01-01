<?php

namespace Tests\Feature\Auth;

use App\Jobs\AuthenticationJobs\SendOTPViaEmailJob;
use App\Jobs\AuthenticationJobs\SendPasswordVaiMailJob;
use App\Models\Edumanageadmin;
use App\Models\OTP;
use App\Models\Schooladmin;
use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsNotificationUsers;
use Tests\TestCase;

/** App admins stand above every school: only they may see, make or change one. */
class AppAdminAccessTest extends TestCase
{
    use RefreshDatabase;
    use SeedsNotificationUsers;

    private const NEW_ADMIN = ['name' => 'New', 'email' => 'new@example.com', 'phone_number' => '2'];

    private Edumanageadmin $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedNotificationUsers();
        $this->admin = Edumanageadmin::create(['name' => 'Root', 'email' => 'root@example.com', 'phone_number' => '1', 'password' => 'secret-password']);
        Queue::fake();
    }

    private function useTokenOf(object $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->withToken($user->createToken('test')->plainTextToken);
    }

    public static function otherUsers(): array
    {
        return ['student' => [Student::class, 'stu-1'], 'teacher' => [Teacher::class, 'tea-1'], 'school admin' => [Schooladmin::class, 'adm-1']];
    }

    #[DataProvider('otherUsers')]
    public function test_other_users_cannot_touch_app_admins(string $class, string $id): void
    {
        $this->useTokenOf($class::find($id));
        $before = (array) DB::table('sss_admins')->first();

        $this->postJson('/api/v1/auth/app-admin/create-app.apdmin', self::NEW_ADMIN)->assertForbidden();
        $this->getJson('/api/v1/app-admin/admins')->assertForbidden()->assertDontSee('root@example.com');
        $this->putJson("/api/v1/app-admin/admins/{$this->admin->id}", ['password' => 'taken-over', 'email' => 'me@example.com'])->assertForbidden();
        $this->deleteJson("/api/v1/app-admin/admins/{$this->admin->id}")->assertForbidden();
        $this->getJson('/api/v1/auth/app-admin/me')->assertForbidden();
        $this->postJson('/api/v1/auth/app-admin/password/change', [])->assertForbidden();

        $this->assertSame([$before], DB::table('sss_admins')->get()->map(fn ($row) => (array) $row)->all());
    }

    public function test_guests_cannot_touch_app_admins(): void
    {
        $this->postJson('/api/v1/auth/app-admin/create-app.apdmin', self::NEW_ADMIN)->assertUnauthorized();
        $this->getJson('/api/v1/app-admin/admins')->assertUnauthorized();
        $this->putJson("/api/v1/app-admin/admins/{$this->admin->id}", ['name' => 'X'])->assertUnauthorized();
        $this->deleteJson("/api/v1/app-admin/admins/{$this->admin->id}")->assertUnauthorized();
    }

    public function test_an_app_admin_manages_app_admins(): void
    {
        $this->useTokenOf($this->admin);

        $this->postJson('/api/v1/auth/app-admin/create-app.apdmin', self::NEW_ADMIN)->assertOk();
        $new = Edumanageadmin::where('email', 'new@example.com')->sole();
        Queue::assertPushed(SendPasswordVaiMailJob::class, fn ($job) => $job->email === 'new@example.com' && password_verify($job->password, $new->password));

        $this->getJson('/api/v1/app-admin/admins')->assertOk()->assertJsonCount(2, 'admins');
        $this->putJson("/api/v1/app-admin/admins/{$new->id}", ['name' => 'Renamed'])->assertOk();
        $this->assertSame('Renamed', $new->refresh()->name);
        $this->deleteJson("/api/v1/app-admin/admins/{$new->id}")->assertOk();
        $this->assertModelMissing($new);
    }

    /** Asking for a password reset needs only the address, so the code must never be in an answer. */
    public function test_a_login_code_is_mailed_and_never_shown(): void
    {
        $this->useTokenOf(Student::find('stu-1'));
        $header = $this->postJson('/api/v1/auth/app-admin/password/reset', ['email' => 'root@example.com'])->assertOk()->json('data.otp_header');

        foreach (['app-admin/otp/resend', 'teacher/request-otp', 'student/resend-otp', 'school-admin/resend-otp'] as $path) {
            $response = $this->postJson("/api/v1/auth/{$path}", [], ['OTP_TOKEN_HEADER' => $header, 'otp-token-header' => $header, 'opt-token-header' => $header]);
            $this->assertNotSame(404, $response->status(), $path);
            $this->assertStringNotContainsString(OTP::where('token_header', $header)->value('otp'), (string) $response->getContent(), $path);
        }
        Queue::assertPushed(SendOTPViaEmailJob::class, fn ($job) => $job->email === 'root@example.com' && $job->otp !== '');
    }

    public function test_the_codes_of_other_users_do_not_open_an_app_admin(): void
    {
        $this->useTokenOf(Student::find('stu-1'));
        // The same id in both tables: only the kind of user tells them apart.
        OTP::create(['token_header' => 'header', 'otp' => 'ABC123', 'expires_at' => now()->addMinutes(5), 'actorable_id' => $this->admin->id, 'actorable_type' => Student::class]);

        foreach (['otp/verify', 'password/reset/verify-otp'] as $path) {
            $this->postJson("/api/v1/auth/app-admin/{$path}", ['otp' => 'ABC123'], ['OTP_TOKEN_HEADER' => 'header']);
        }

        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_type' => Edumanageadmin::class]);
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    public function test_the_table_is_renamed_with_its_admins(): void
    {
        $migration = require database_path('migrations/00_system/2027_01_01_100000_rename_app_admin_to_sss_admins.php');
        $migration->down();
        $this->assertTrue(Schema::hasTable('app_admin') && ! Schema::hasTable('sss_admins'));
        // A table made by hand on a server, with one known and one unknown admin.
        Schema::create('edumanage_admin', function ($table) {
            foreach (['id', 'name', 'email', 'phone_number', 'password', 'extra'] as $column) {
                $table->string($column)->nullable();
            }
        });
        DB::table('edumanage_admin')->insert([
            ['id' => 'other-id', 'name' => 'Root', 'email' => 'root@example.com', 'phone_number' => '1', 'password' => 'x', 'extra' => null],
            ['id' => 'hand-1', 'name' => 'Hand', 'email' => 'hand@example.com', 'phone_number' => null, 'password' => 'hash', 'extra' => 'e'],
        ]);

        $migration->up();
        $migration->up();

        $this->assertFalse(Schema::hasTable('app_admin'));
        $this->assertSame(['hand@example.com', 'root@example.com'], Edumanageadmin::orderBy('email')->pluck('email')->all());
        $this->assertSame('hash', DB::table('sss_admins')->where('id', 'hand-1')->value('password'));
        $this->assertSame(2, DB::table('edumanage_admin')->count());
    }
}
