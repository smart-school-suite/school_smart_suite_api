<?php

namespace Tests\Feature\Teacher;

use App\Exceptions\AppException;
use App\Exceptions\AuthException;
use App\Models\Schooladmin;
use App\Models\Schoolbranches;
use App\Models\Teacher;
use App\Services\Auth\Teacher\CreateTeacherService;
use App\Services\Teacher\TeacherService;
use App\Services\Teacher\TeacherSpecialtyService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * One teacher, several branches: main and annex belong to one school,
 * other to an unrelated institution.
 */
class TeacherBranchesTest extends TestCase
{
    use RefreshDatabase;

    private const LEVEL = '11111111-1111-4111-8111-111111111111';
    private const LEVEL_2 = '22222222-2222-4222-8222-222222222222';
    private const QUALIFICATION = '33333333-3333-4333-8333-333333333333';

    private object $admin;

    protected function setUp(): void
    {
        parent::setUp();
        (new RoleSeeder())->run();
        $this->admin = (object) ['id' => 'nobody'];

        DB::table('school_branches')->insert([
            ['id' => 'main', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN'],
            ['id' => 'annex', 'school_id' => 'school-1', 'name' => 'Annex', 'abbreviation' => 'AN'],
            ['id' => 'other', 'school_id' => 'school-2', 'name' => 'Secret College', 'abbreviation' => 'SC'],
        ]);
        foreach (['main', 'annex', 'other'] as $branch) {
            DB::table('school_admins')->insert(['id' => "adm-{$branch}", 'first_name' => 'A', 'last_name' => $branch, 'name' => "A {$branch}", 'email' => "{$branch}@example.test", 'password' => 'x', 'username' => $branch, 'school_branch_id' => $branch]);
        }
        foreach ([self::LEVEL => 100, self::LEVEL_2 => 200] as $id => $level) {
            DB::table('levels')->insert(['id' => $id, 'name' => "Level $level", 'level' => $level, 'program_name' => $id, 'level_type_id' => 't']);
        }
        DB::table('qualifications')->insert(['id' => self::QUALIFICATION, 'name' => 'Master of Science', 'abbreviation' => 'MSc', 'level' => 'masters', 'status' => 'active']);
    }

    private function school(string $id): Schoolbranches
    {
        return Schoolbranches::findOrFail($id);
    }

    private function register(string $branch, array $overrides = []): Teacher
    {
        return app(CreateTeacherService::class)->createInstructor([
            'name' => 'Ada Lovelace', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test',
            'gender_id' => 'g', 'phone' => '677123456', ...$this->details(), ...$overrides,
        ], $this->school($branch), $this->admin);
    }

    private function details(string $level = self::LEVEL): array
    {
        return [
            'allowed_level_ids' => [$level],
            'qualifications' => [['qualification_id' => self::QUALIFICATION, 'field_of_study' => 'CS', 'institution' => 'UB', 'year' => '2020']],
        ];
    }

    private function as(string $branch): static
    {
        $admin = Schooladmin::findOrFail("adm-{$branch}");
        Sanctum::actingAs($admin);

        return $this->actingAs($admin, 'schooladmin');
    }

    private function levels(string $teacherId, string $branch): array
    {
        return DB::table('teacher_levels')->where('teacher_id', $teacherId)->where('school_branch_id', $branch)->pluck('level_id')->all();
    }

    private function refusal(callable $action): AppException
    {
        try {
            $action();
        } catch (AppException $e) {
            return $e;
        }
        $this->fail('Expected a refusal.');
    }

    // ── Who is the same person ───────────────────────────────────────────

    public function test_registering_the_same_person_in_another_branch_reuses_the_account(): void
    {
        $first = $this->register('main');
        $second = $this->register('annex', ['email' => 'ADA@example.test ', 'phone' => null, 'name' => 'ada  lovelace', ...$this->details(self::LEVEL_2)]);

        $this->assertFalse($first->was_existing);
        $this->assertTrue($second->was_existing);
        $this->assertSame($first->id, $second->id);
        $this->assertSame('annex', $second->school_branch_id);
        $this->assertSame('677123456', $second->phone, 'The account keeps its own details.');
        $this->assertSame(1, DB::table('teachers')->count());
        // Each branch keeps its own levels.
        $this->assertSame([self::LEVEL], $this->levels($first->id, 'main'));
        $this->assertSame([self::LEVEL_2], $this->levels($first->id, 'annex'));
    }

    public function test_people_are_never_merged_on_a_name_or_an_unconfirmed_email(): void
    {
        $this->register('main');

        // Same name and phone, other email: another person.
        $this->assertFalse($this->register('annex', ['email' => 'other.ada@example.test'])->was_existing);
        // Same email, nothing else matching.
        $this->refusal(fn() => $this->register('annex', ['name' => 'Bob Noah', 'phone' => '699000000']));
        // Another institution can't confirm someone by name: it takes the phone number too.
        $this->refusal(fn() => $this->register('other', ['phone' => '699000000']));
        $this->assertSame(2, DB::table('teachers')->count());
        $this->assertSame(0, DB::table('teacher_school_branches')->where('school_branch_id', 'other')->count());

        $this->assertTrue($this->register('other', ['phone' => '+237 677 12 34 56'])->was_existing);
        $this->assertSame(2, DB::table('teachers')->count());
    }

    public function test_an_email_shared_by_several_accounts_is_not_guessed(): void
    {
        foreach (['t1' => 'main', 't2' => 'main'] as $id => $branch) {
            $this->seedTeacher(['id' => $id, 'name' => 'Ada Lovelace', 'first_name' => 'Ada', 'last_name' => 'L', 'username' => $id, 'email' => 'ada@example.test', 'password' => 'x', 'gender_id' => 'g', 'school_branch_id' => $branch]);
        }

        $this->refusal(fn() => $this->register('annex'));
        $this->assertSame(2, DB::table('teacher_school_branches')->count());
    }

    public function test_the_same_teacher_cannot_be_registered_twice_in_a_branch(): void
    {
        $this->register('main');

        $this->expectException(AuthException::class);
        $this->register('main');
    }

    // ── Adding existing teachers ─────────────────────────────────────────

    public function test_a_teacher_of_a_sibling_branch_is_found_and_added(): void
    {
        $teacher = $this->register('main');
        $this->register('other', ['email' => 'secret@example.test', 'name' => 'Secret Person', 'phone' => '655555555']);

        $list = $this->as('annex')->getJson('/api/v1/teacher/assignable')->assertOk()->json('data');
        $this->assertSame([$teacher->id], array_column($list, 'id'), 'Only the school\'s own teachers are offered.');
        $this->assertSame([['id' => 'main', 'name' => 'Main']], $list[0]['branches']);
        $this->assertSame([self::LEVEL], array_column($list[0]['levels'], 'id'));
        $this->getJson('/api/v1/teacher/assignable?search=nobody')->assertOk()->assertJsonCount(0, 'data');

        // Without qualifications, those the school already recorded are used.
        $this->postJson('/api/v1/teacher/assign-existing', ['teacher_id' => $teacher->id, 'allowed_level_ids' => [self::LEVEL_2]])
            ->assertOk()
            ->assertJsonPath('data.school_branch_id', 'annex');
        $this->postJson('/api/v1/teacher/assign-existing', ['teacher_id' => $teacher->id, ...$this->details()])->assertStatus(409);

        $this->assertSame([self::LEVEL], $this->levels($teacher->id, 'main'));
        $this->assertSame([self::LEVEL_2], $this->levels($teacher->id, 'annex'));
        $this->assertSame('UB', DB::table('teacher_qualifications')->where('school_branch_id', 'annex')->value('institution'));
        $this->getJson('/api/v1/teacher/assignable')->assertJsonCount(0, 'data');
        $this->assertSame([$teacher->id], collect($this->getJson('/api/v1/teacher/teachers')->assertOk()->json('data'))->pluck('id')->all());
    }

    public function test_the_form_learns_early_that_a_teacher_already_has_an_account(): void
    {
        $teacher = $this->register('main');
        $this->register('annex', ['email' => 'bob@example.test', 'name' => 'Bob Noah', 'phone' => '655555555']);
        $lookup = fn(array $data) => $this->postJson('/api/v1/teacher/lookup', $data)->assertOk()->json('data');
        $ada = ['email' => 'Ada@example.test', 'phone' => '677123456', 'name' => 'Ada L.'];

        $this->as('annex');
        $this->assertSame(['status' => 'new', 'teacher' => null, 'name_taken' => false], $lookup(['email' => 'new@example.test', 'name' => 'New Person']));
        $this->assertTrue($lookup(['email' => 'new@example.test', 'name' => 'Bob Noah'])['name_taken']);
        $this->assertSame('in_branch', $lookup(['email' => 'bob@example.test'])['status']);
        $this->assertSame(['status' => 'unconfirmed', 'teacher' => null], $lookup(['email' => 'ada@example.test', 'phone' => '600000000', 'name' => 'X Y']));

        $found = $lookup($ada);
        $this->assertSame(['existing', true, $teacher->id], [$found['status'], $found['same_school'], $found['teacher']['id']]);
        $this->assertSame([['id' => 'main', 'name' => 'Main']], $found['teacher']['branches']);
        $this->assertSame([self::LEVEL], array_column($found['teacher']['levels'], 'id'));
        $this->assertSame('CS', $found['teacher']['qualifications'][0]['field_of_study']);

        // Another institution learns only who they are, and only with the phone number.
        $this->as('other');
        $this->assertSame('unconfirmed', $lookup(['email' => 'ada@example.test', 'name' => 'Ada Lovelace'])['status']);
        $found = $lookup($ada);
        $this->assertFalse($found['same_school']);
        $this->assertSame(['name', 'first_name', 'last_name', 'email', 'phone'], array_keys($found['teacher']));
        $this->postJson('/api/v1/teacher/lookup', ['email' => 'nope'])->assertStatus(422);
        $this->assertSame(2, DB::table('teacher_school_branches')->count(), 'Looking someone up changes nothing.');
    }

    public function test_another_institution_adds_a_teacher_only_by_email_and_phone(): void
    {
        $teacher = $this->register('main');
        $this->as('other');

        $this->postJson('/api/v1/teacher/assign-existing', ['teacher_id' => $teacher->id, ...$this->details()])->assertStatus(404);
        $this->postJson('/api/v1/teacher/assign-existing', ['email' => 'ada@example.test', ...$this->details()])->assertStatus(422);
        $this->postJson('/api/v1/teacher/assign-existing', ['email' => 'ada@example.test', 'phone' => '600000000', ...$this->details()])->assertStatus(409);
        $this->postJson('/api/v1/teacher/assign-existing', ['email' => 'ada@example.test', 'phone' => '677 123 456', 'allowed_level_ids' => [self::LEVEL]])->assertOk();
        $this->assertSame(0, DB::table('teacher_qualifications')->where('school_branch_id', 'other')->count(), 'Nothing is copied from another institution.');

        // Neither institution sees that the teacher also works for the other.
        foreach (['other' => 'Main', 'main' => 'Secret College'] as $branch => $hidden) {
            $response = $this->as($branch)->getJson("/api/v1/teacher/{$teacher->id}/branches")->assertOk();
            $this->assertStringNotContainsString($hidden, $response->content());
            $this->assertCount(1, $response->json('data.branches'));
            $details = $this->getJson("/api/v1/teacher/{$teacher->id}")->assertOk()->content();
            $this->assertStringNotContainsString($hidden, $details);
            $this->assertSame(1, substr_count($details, '"level_type_id"'), 'Only the branch\'s own levels.');
        }
    }

    public function test_teachers_of_other_branches_cannot_be_reached(): void
    {
        $teacher = $this->register('main');
        $this->as('annex');

        $this->getJson("/api/v1/teacher/{$teacher->id}")->assertStatus(404);
        $this->getJson("/api/v1/teacher/{$teacher->id}/branches")->assertStatus(404);
        $this->deleteJson("/api/v1/teacher/{$teacher->id}")->assertStatus(404);
        $this->postJson("/api/v1/teacher/{$teacher->id}/transfer", ['school_branch_id' => 'annex'])->assertStatus(422);
        $this->assertSame(1, Teacher::inBranch('main')->count());
    }

    // ── The branch's own information ─────────────────────────────────────

    public function test_changing_levels_or_status_in_one_branch_leaves_the_other(): void
    {
        $teacher = $this->register('main');
        $this->register('annex');
        $service = app(TeacherService::class);

        $updated = $service->updateTeacher(['allowed_level_ids' => [self::LEVEL_2], 'qualifications' => []], $teacher->id, $this->school('main'), $this->admin);
        $service->deactivateTeacher($teacher->id, $this->school('main'), $this->admin);

        $this->assertSame([self::LEVEL_2], $updated->levels->pluck('id')->all());
        $this->assertSame([self::LEVEL], $this->levels($teacher->id, 'annex'));
        $this->assertSame(['annex'], DB::table('teacher_qualifications')->pluck('school_branch_id')->all());
        $this->assertSame('inactive', Teacher::inBranch('main')->find($teacher->id)->status);
        $this->assertSame('active', Teacher::inBranch('annex')->find($teacher->id)->status);
    }

    public function test_an_institution_cannot_change_the_account_another_one_also_uses(): void
    {
        $teacher = $this->register('main');
        $service = app(TeacherService::class);
        $service->updateTeacher(['phone' => '677123457'], $teacher->id, $this->school('main'), $this->admin);
        $this->register('other', ['phone' => '677123457']);

        $refused = $this->refusal(fn() => $service->updateTeacher(['email' => 'taken-over@example.test'], $teacher->id, $this->school('other'), $this->admin));
        $this->assertStringNotContainsString('Main', $refused->getMessage());
        $this->assertSame('ada@example.test', $teacher->fresh()->email);
        // Its own information, or sending the same details back, is fine.
        $service->updateTeacher(['email' => 'ada@example.test', 'allowed_level_ids' => [self::LEVEL_2]], $teacher->id, $this->school('other'), $this->admin);
        $this->assertSame([self::LEVEL_2], $this->levels($teacher->id, 'other'));
    }

    public function test_an_email_of_another_teacher_is_refused(): void
    {
        $this->register('main');
        $bob = $this->register('annex', ['email' => 'bob@example.test', 'name' => 'Bob', 'phone' => '655555555']);

        $this->refusal(fn() => app(TeacherService::class)->updateTeacher(['email' => 'ada@example.test'], $bob->id, $this->school('annex'), $this->admin));
        $this->assertSame('bob@example.test', $bob->fresh()->email);
    }

    // ── Leaving, coming back and moving ──────────────────────────────────

    public function test_removing_a_teacher_keeps_the_account_and_its_history(): void
    {
        $teacher = $this->register('main');
        $this->register('annex');
        DB::table('courses')->insert(['id' => 'c1', 'course_code' => 'C1', 'course_title' => 'Algorithms', 'credit' => 3, 'status' => 'active', 'semester_id' => 's', 'school_branch_id' => 'main']);
        foreach (['main', 'annex'] as $branch) {
            DB::table('teacher_course_preferences')->insert(['id' => "p-{$branch}", 'teacher_id' => $teacher->id, 'course_id' => 'c1', 'school_branch_id' => $branch]);
        }

        $this->as('main')->deleteJson("/api/v1/teacher/{$teacher->id}")->assertOk();

        $this->assertNotNull(Teacher::find($teacher->id));
        $this->assertSame(0, Teacher::inBranch('main')->count());
        $this->assertSame(1, Teacher::inBranch('annex')->count());
        $this->assertSame(['p-annex'], DB::table('teacher_course_preferences')->pluck('id')->all());
        $membership = $teacher->memberships()->where('school_branch_id', 'main')->first();
        $this->assertNotNull($membership->left_at);
        $this->assertSame('removed', $membership->history[0]['reason']);
        $this->assertSame('Algorithms', $membership->history[0]['courses'][0]['title']);
        $this->assertSame([self::LEVEL], $this->levels($teacher->id, 'main'), 'What the branch recorded is kept.');

        // The sister branch still sees when they worked here.
        $branches = $this->as('annex')->getJson("/api/v1/teacher/{$teacher->id}/branches")->assertOk()->json('data');
        $this->assertSame(['annex' => 'active', 'main' => 'left'], array_column($branches['branches'], 'status', 'school_branch_id'));

        // Coming back reopens the membership and keeps the earlier period.
        $this->assertTrue($this->register('main')->was_existing);
        $membership->refresh();
        $this->assertNull($membership->left_at);
        $this->assertCount(1, $membership->history);
        $this->assertSame(2, DB::table('teacher_school_branches')->count());
    }

    public function test_a_teacher_still_on_a_running_timetable_is_not_removed(): void
    {
        $teacher = $this->register('main');
        DB::table('school_semesters')->insert(['id' => 'sem', 'start_date' => now()->subMonth(), 'end_date' => now()->addMonth(), 'semester_id' => 's', 'school_year_id' => 'y', 'school_branch_id' => 'main']);
        DB::table('timetable_versions')->insert(['id' => 'v', 'version_number' => 1, 'label' => 'Version 1', 'school_semester_id' => 'sem', 'school_branch_id' => 'main']);
        DB::table('timetable_slots')->insert(['id' => 'slot', 'version_id' => 'v', 'teacher_id' => $teacher->id, 'course_id' => 'c', 'hall_id' => 'h', 'day_of_week' => 'monday', 'start_time' => '08:00', 'end_time' => '10:00', 'school_branch_id' => 'main']);

        $this->as('main')->deleteJson("/api/v1/teacher/{$teacher->id}")->assertStatus(409);
        $this->postJson("/api/v1/teacher/{$teacher->id}/transfer", ['school_branch_id' => 'annex'])->assertStatus(409);
        $this->assertSame(['main'], DB::table('teacher_school_branches')->whereNull('left_at')->pluck('school_branch_id')->all());

        // Once the semester is over the slots are history, and stay.
        DB::table('school_semesters')->update(['end_date' => now()->subDay()]);
        $this->deleteJson("/api/v1/teacher/{$teacher->id}")->assertOk();
        $this->assertSame(1, DB::table('timetable_slots')->where('teacher_id', $teacher->id)->count());
    }

    public function test_a_transfer_moves_the_teacher_within_the_school_only(): void
    {
        $teacher = $this->register('main');
        $this->as('main');

        $this->postJson("/api/v1/teacher/{$teacher->id}/transfer", ['school_branch_id' => 'other'])->assertStatus(422);
        $this->postJson("/api/v1/teacher/{$teacher->id}/transfer", ['school_branch_id' => 'main'])->assertStatus(422);
        $this->postJson("/api/v1/teacher/{$teacher->id}/transfer", ['school_branch_id' => 'annex'])
            ->assertOk()
            ->assertJsonPath('data.to.name', 'Annex');

        $this->assertSame(0, Teacher::inBranch('main')->count());
        $this->assertSame($teacher->id, Teacher::inBranch('annex')->sole()->id);
        $this->assertSame([self::LEVEL], $this->levels($teacher->id, 'annex'));
        $this->assertSame('CS', DB::table('teacher_qualifications')->where('school_branch_id', 'annex')->value('field_of_study'));
        $this->assertSame('Annex', $teacher->memberships()->where('school_branch_id', 'main')->first()->history[0]['moved_to']);
    }

    public function test_bulk_delete_removes_from_this_branch(): void
    {
        $teacher = $this->register('main');
        $this->register('annex');

        $this->as('main')->deleteJson('/api/v1/teacher/bulk-delete', ['teacherIds' => [['teacher_id' => $teacher->id]]])->assertOk();

        $this->assertSame(['annex'], DB::table('teacher_school_branches')->whereNull('left_at')->pluck('school_branch_id')->all());
    }

    public function test_only_admins_manage_a_teachers_branches(): void
    {
        $teacher = $this->register('main');
        DB::table('activation_code_usages')->insert(['id' => 'u', 'activated_at' => now()->subDay(), 'expires_at' => now()->addDay(), 'actorable_id' => $teacher->id, 'actorable_type' => Teacher::class, 'school_branch_id' => 'main', 'country_id' => 'c', 'activation_code_id' => 'a']);
        Sanctum::actingAs(Teacher::find($teacher->id));

        $this->getJson('/api/v1/teacher/assignable')->assertStatus(401);
        $this->postJson("/api/v1/teacher/{$teacher->id}/transfer", ['school_branch_id' => 'annex'])->assertStatus(401);
    }

    public function test_specialties_are_assigned_within_the_branch(): void
    {
        $teacher = $this->register('main');
        $this->register('annex');
        foreach (['main', 'annex'] as $branch) {
            DB::table('specialties')->insert(['id' => "sp-{$branch}", 'specialty_name' => 'SWE', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => $branch, 'department_id' => 'd', 'level_id' => self::LEVEL]);
            DB::table('teacher_specialty_preferences')->insert(['id' => "tsp-{$branch}", 'teacher_id' => $teacher->id, 'specialty_id' => "sp-{$branch}", 'school_branch_id' => $branch]);
        }

        $row = app(TeacherService::class)->getAllTeachers($this->school('main'))->sole();
        $this->assertSame(1, (int) $row['num_assigned_specialties']);
        // Assigned in this branch already, whatever they teach in the other.
        $this->refusal(fn() => app(TeacherSpecialtyService::class)->getAssignableTeachers($this->school('main'), 'sp-main'));
        DB::table('teacher_specialty_preferences')->where('school_branch_id', 'main')->delete();
        $this->assertCount(1, app(TeacherSpecialtyService::class)->getAssignableTeachers($this->school('main'), 'sp-main'));
    }

    public function test_listing_teachers_takes_the_same_queries_however_many_there_are(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(TeacherService::class)->getAllTeachers($this->school('main'));

            return count(DB::getQueryLog());
        };
        $this->ensureTeachers(['t1'], 'main');
        $one = $count();
        $this->ensureTeachers(array_map(fn(int $i) => "t{$i}", range(2, 30)), 'main');

        $this->assertSame($one, $count());
    }
}
