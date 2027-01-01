<?php

namespace Tests\Feature\Auth;

use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsNotificationUsers;
use Tests\TestCase;

/** PATCH auth/student/profile: a student changes their own username or phone, nothing else. */
class StudentProfileUpdateTest extends TestCase
{
    use \Tests\Concerns\ActivatesStudents;
    use RefreshDatabase, SeedsNotificationUsers;

    private const URL = '/api/v1/auth/student/profile';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedNotificationUsers();
        DB::table('students')->where('id', 'stu-2')->update(['username' => 'taken.name', 'phone' => '+237670000002']);

        $this->activateStudents();
    }

    public function test_a_student_changes_their_username_and_phone(): void
    {
        $student = $this->signIn('student', 'stu-1')
            ->patchJson(self::URL, ['username' => '  Ada.Lovelace_1 ', 'phone' => '+237 677-12.34 (56)'])
            ->assertOk()
            ->json('data');

        $this->assertSame('ada.lovelace_1', $student['username']);
        $this->assertSame('+237677123456', $student['phone']);
        // Same shape as GET auth/student/me.
        $this->assertArrayHasKey('tuition_summary', $student);
        $this->assertSame(['ada.lovelace_1', '+237677123456'], [Student::find('stu-1')->username, Student::find('stu-1')->phone]);
    }

    public function test_one_field_alone_can_change(): void
    {
        $this->signIn('student', 'stu-1')->patchJson(self::URL, ['phone' => '677123456'])->assertOk();

        $student = Student::find('stu-1');
        $this->assertSame('677123456', $student->phone);
        $this->assertSame('stu-1', $student->username);
    }

    public function test_other_fields_are_refused_and_nothing_is_saved(): void
    {
        $this->signIn('student', 'stu-1')
            ->patchJson(self::URL, ['username' => 'new.name', 'first_name' => 'Hacker', 'specialty_id' => 'x'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['first_name', 'specialty_id']);

        $student = Student::find('stu-1');
        $this->assertSame('stu-1', $student->username);
        $this->assertSame('stu-1', $student->first_name);
    }

    public function test_usernames_and_phones_must_be_valid_and_free(): void
    {
        $this->signIn('student', 'stu-1');

        $this->patchJson(self::URL, ['username' => 'taken.name'])->assertStatus(422)->assertJsonValidationErrors('username');
        $this->patchJson(self::URL, ['username' => 'ab'])->assertStatus(422)->assertJsonValidationErrors('username');
        $this->patchJson(self::URL, ['username' => '.dot.first'])->assertStatus(422)->assertJsonValidationErrors('username');
        $this->patchJson(self::URL, ['username' => 'has space'])->assertStatus(422)->assertJsonValidationErrors('username');
        $this->patchJson(self::URL, ['username' => ''])->assertStatus(422)->assertJsonValidationErrors('username');
        $this->patchJson(self::URL, ['phone' => '+237 670 000 002'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->patchJson(self::URL, ['phone' => '12345'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->patchJson(self::URL, ['phone' => 'call me'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->patchJson(self::URL, [])->assertStatus(422)->assertJsonValidationErrors('profile');
    }

    public function test_usernames_can_have_emoji(): void
    {
        $this->signIn('student', 'stu-1');

        // Graphemes count once: a skin-toned, joined emoji, a flag and a keycap.
        $this->patchJson(self::URL, ['username' => ' Ada👩🏽‍💻🇨🇲1️⃣ '])->assertOk()->assertJsonPath('data.username', 'ada👩🏽‍💻🇨🇲1️⃣');
        $this->assertSame('ada👩🏽‍💻🇨🇲1️⃣', Student::find('stu-1')->username);

        $this->patchJson(self::URL, ['username' => '🔥🔥🔥'])->assertOk();
        // 30 graphemes, 145 code points: still fits the column.
        $this->patchJson(self::URL, ['username' => 'ab'.str_repeat('👨‍👩‍👧‍👦', 20)])->assertOk();
    }

    public function test_emoji_usernames_follow_the_same_rules(): void
    {
        $this->signIn('student', 'stu-1');

        $this->patchJson(self::URL, ['username' => '🔥🔥'])->assertStatus(422)
            ->assertJsonValidationErrors(['username' => 'at least 3 characters']);
        $this->patchJson(self::URL, ['username' => str_repeat('😀', 31)])->assertStatus(422)
            ->assertJsonValidationErrors(['username' => 'at most 30 characters']);
        $this->patchJson(self::URL, ['username' => str_repeat('👨‍👩‍👧‍👦', 25)])->assertStatus(422)
            ->assertJsonValidationErrors(['username' => 'at most 30 characters']);
        $this->patchJson(self::URL, ['username' => '_😀😀'])->assertStatus(422)
            ->assertJsonValidationErrors(['username' => 'Start your username']);
        // Accented letters, symbols that are not emoji, spaces and invisible characters stay out.
        foreach (['josé', 'a+b©', 'ab 😀', "ab\u{200B}c"] as $bad) {
            $this->patchJson(self::URL, ['username' => $bad])->assertStatus(422)->assertJsonValidationErrors('username');
        }
    }

    public function test_an_emoji_username_must_be_free_but_a_different_emoji_does_not_clash(): void
    {
        DB::table('students')->where('id', 'stu-2')->update(['username' => 'jane😀']);
        $this->signIn('student', 'stu-1');

        $this->patchJson(self::URL, ['username' => 'Jane😀'])->assertStatus(422)
            ->assertJsonValidationErrors(['username' => 'taken']);
        $this->patchJson(self::URL, ['username' => 'jane🎉'])->assertOk();
    }

    public function test_keeping_your_own_username_is_fine(): void
    {
        $this->signIn('student', 'stu-2')->patchJson(self::URL, ['username' => 'taken.name', 'phone' => '+237670000002'])->assertOk();
    }

    public function test_only_students_can_use_it(): void
    {
        $this->patchJson(self::URL, ['username' => 'someone'])->assertUnauthorized();
    }

    public function test_a_student_cannot_change_their_date_of_birth(): void
    {
        DB::table('students')->where('id', 'stu-1')->update(['DOB' => '2008-05-14']);
        $this->signIn('student', 'stu-1');

        $this->patchJson(self::URL, ['DOB' => '2001-01-01'])->assertStatus(422)->assertJsonValidationErrors('DOB');
        // Nor through the admin route: managing students needs a school admin.
        $this->putJson('/api/v1/student/stu-1', ['DOB' => '2001-01-01'])->assertUnauthorized();

        $this->assertSame('2008-05-14', substr((string) Student::find('stu-1')->DOB, 0, 10));
    }
}
