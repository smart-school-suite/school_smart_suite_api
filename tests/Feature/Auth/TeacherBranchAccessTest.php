<?php

namespace Tests\Feature\Auth;

use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ActivatesTeachers;
use Tests\TestCase;

/** One sign-in, several branches: every request acts in one branch the teacher works in. */
class TeacherBranchAccessTest extends TestCase
{
    use ActivatesTeachers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('school_branches')->insert([
            ['id' => 'b1', 'school_id' => 's1', 'name' => 'Main', 'abbreviation' => 'MN'],
            ['id' => 'b2', 'school_id' => 's2', 'name' => 'College', 'abbreviation' => 'CL'],
            ['id' => 'b3', 'school_id' => 's3', 'name' => 'Stranger', 'abbreviation' => 'ST'],
        ]);
        $this->seedTeacher([
            'id' => 't', 'name' => 'Jane T', 'first_name' => 'Jane', 'last_name' => 'T', 'email' => 'jane@school.test',
            'password' => Hash::make('secret-password'), 'username' => 'jane', 'gender_id' => 'g', 'school_branch_id' => 'b1',
        ]);
        $this->addTeacherToBranch('t', 'b2', ['joined_at' => now()->subMonth()]);
        foreach (['b1', 'b2'] as $branch) {
            $this->activateTeacher('t', $branch);
            DB::table('specialties')->insert(['id' => "sp-{$branch}", 'specialty_name' => "Specialty {$branch}", 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => $branch, 'department_id' => 'd', 'level_id' => 'l']);
            DB::table('teacher_specialty_preferences')->insert(['id' => "tsp-{$branch}", 'teacher_id' => 't', 'specialty_id' => "sp-{$branch}", 'school_branch_id' => $branch]);
        }
    }

    private function in(?string $branch, string $url = 'me', string $method = 'GET'): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = Teacher::find('t')->createToken('teacherToken')->plainTextToken;

        return $this->json($method, "/api/v1/auth/teacher/{$url}", [], ['Authorization' => "Bearer {$token}", ...($branch ? ['X-School-Branch' => $branch] : [])]);
    }

    public function test_the_header_chooses_the_branch_and_its_data(): void
    {
        foreach (['b1' => 'b1', 'b2' => 'b2', '' => 'b1'] as $header => $expected) {
            $content = $this->in($header ?: null)->assertOk()->content();
            $this->assertStringContainsString("Specialty {$expected}", $content);
            $this->assertStringNotContainsString('Specialty ' . ($expected === 'b1' ? 'b2' : 'b1'), $content);
        }
    }

    public function test_the_teacher_sees_every_branch_they_work_in(): void
    {
        $branches = $this->in('b2', 'branches')->assertOk()->json('data');

        $this->assertSame(['b1' => false, 'b2' => true], array_column($branches, 'is_current', 'id'));
    }

    public function test_a_branch_the_teacher_does_not_work_in_is_closed(): void
    {
        $this->in('b3')->assertStatus(403)->assertJsonPath('meta.error_code', 'BRANCH_ACCESS_DENIED');

        DB::table('teacher_school_branches')->where('school_branch_id', 'b2')->update(['left_at' => now()]);
        $this->in('b2')->assertStatus(403)->assertJsonPath('meta.error_code', 'BRANCH_ACCESS_DENIED');
        $this->in('b1')->assertOk();
        // The app can always sign out, whatever branch it still has selected.
        $this->in('b2', 'logout', 'POST')->assertOk();
    }

    public function test_deactivation_and_activation_count_per_branch(): void
    {
        DB::table('teacher_school_branches')->where('school_branch_id', 'b1')->update(['status' => 'inactive']);
        $this->in('b1')->assertStatus(403)->assertJsonPath('meta.error_code', 'ACCOUNT_DEACTIVATED');
        $this->in('b2')->assertOk();
        $this->assertStringContainsString('Specialty b2', $this->in(null)->assertOk()->content(), 'The default branch is one they can use.');

        DB::table('activation_code_usages')->where('school_branch_id', 'b2')->delete();
        $this->in('b2')->assertStatus(403)->assertJsonPath('meta.error_code', 'SUBSCRIPTION_INACTIVE');
    }

    public function test_signing_in_works_while_any_branch_is_open_and_not_without_one(): void
    {
        Mail::fake();
        $login = fn() => $this->postJson('/api/v1/auth/teacher/login', ['email' => 'jane@school.test', 'password' => 'secret-password']);

        DB::table('teacher_school_branches')->where('school_branch_id', 'b1')->update(['status' => 'inactive']);
        $login()->assertOk();
        DB::table('teacher_school_branches')->update(['left_at' => now()]);
        $login()->assertStatus(403);
    }
}
