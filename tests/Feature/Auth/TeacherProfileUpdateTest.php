<?php

namespace Tests\Feature\Auth;

use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ActivatesTeachers;
use Tests\Concerns\SeedsNotificationUsers;
use Tests\TestCase;

/** PATCH auth/teacher/profile: a teacher changes their own username, phone or address, nothing else. */
class TeacherProfileUpdateTest extends TestCase
{
    use ActivatesTeachers, RefreshDatabase, SeedsNotificationUsers;

    private const URL = '/api/v1/auth/teacher/profile';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedNotificationUsers();
        $this->seedTeacher(['id' => 'tea-2', 'name' => 'Ben K', 'first_name' => 'Ben', 'last_name' => 'K', 'password' => 'x', 'username' => 'Taken.Name', 'phone' => '+237670000002', 'email' => 'ben@example.test', 'gender_id' => 'g', 'school_branch_id' => 'branch-1']);
        $this->activateTeachers();
    }

    public function test_a_teacher_changes_their_username_phone_and_address(): void
    {
        $teacher = $this->signIn('teacher', 'tea-1')
            ->patchJson(self::URL, ['username' => '  Ada.Lovelace🌻 ', 'phone' => '+237 677-12.34 (56)', 'address' => ' Molyko, Buea '])
            ->assertOk()
            ->json('data');

        $saved = ['ada.lovelace🌻', '+237677123456', 'Molyko, Buea'];
        $this->assertSame($saved, [$teacher['username'], $teacher['phone'], $teacher['address']]);
        $this->assertSame($saved, array_values(Teacher::find('tea-1')->only(['username', 'phone', 'address'])));
        // Same shape as GET auth/teacher/me, and nothing secret.
        $this->assertArrayHasKey('schoolbranches', $teacher);
        $this->assertArrayNotHasKey('password', $teacher);
    }

    public function test_one_field_alone_can_change_and_the_address_can_be_cleared(): void
    {
        DB::table('teachers')->where('id', 'tea-1')->update(['address' => 'Buea', 'phone' => '677000000']);

        $this->signIn('teacher', 'tea-1')->patchJson(self::URL, ['address' => ''])->assertOk()->assertJsonPath('data.address', null);

        $this->assertSame(['ada', '677000000', null], array_values(Teacher::find('tea-1')->only(['username', 'phone', 'address'])));
    }

    public function test_other_fields_are_refused_and_nothing_is_saved(): void
    {
        $this->signIn('teacher', 'tea-1')
            ->patchJson(self::URL, ['username' => 'new.name', 'email' => 'me@else.test', 'status' => 'active', 'password' => 'secret'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'status', 'password']);

        $this->assertSame(['ada', 'ada@example.test', 'x'], array_values(array_intersect_key((array) DB::table('teachers')->where('id', 'tea-1')->first(['username', 'email', 'password']), ['username' => 1, 'email' => 1, 'password' => 1])));
    }

    public function test_values_must_be_valid_and_free(): void
    {
        $this->signIn('teacher', 'tea-1');

        foreach ([['username' => 'taken.name'], ['username' => 'ab'], ['username' => 'has space'], ['username' => ''],
            ['phone' => '+237 670 000 002'], ['phone' => '12345'], ['phone' => 'call me'], ['phone' => ''],
            ['address' => str_repeat('a', 201)], ['address' => ['x']]] as $bad) {
            $this->patchJson(self::URL, $bad)->assertStatus(422)->assertJsonValidationErrors(array_key_first($bad));
        }
        $this->patchJson(self::URL, [])->assertStatus(422)->assertJsonValidationErrors('profile');
    }

    public function test_keeping_your_own_details_is_fine(): void
    {
        $this->signIn('teacher', 'tea-2')->patchJson(self::URL, ['username' => 'taken.name', 'phone' => '+237670000002'])->assertOk();
    }

    public function test_only_teachers_can_use_it(): void
    {
        $this->patchJson(self::URL, ['username' => 'someone'])->assertUnauthorized();
        $status = $this->signIn('student', 'stu-1')->patchJson(self::URL, ['username' => 'someone'])->status();
        $this->assertContains($status, [401, 403]);
        $this->assertSame('stu-1', DB::table('students')->where('id', 'stu-1')->value('username'));
    }
}
