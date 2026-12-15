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
    use RefreshDatabase, SeedsNotificationUsers;

    private const URL = '/api/v1/auth/student/profile';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedNotificationUsers();
        DB::table('students')->where('id', 'stu-2')->update(['username' => 'taken.name', 'phone' => '+237670000002']);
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

    public function test_keeping_your_own_username_is_fine(): void
    {
        $this->signIn('student', 'stu-2')->patchJson(self::URL, ['username' => 'taken.name', 'phone' => '+237670000002'])->assertOk();
    }

    public function test_only_students_can_use_it(): void
    {
        $this->patchJson(self::URL, ['username' => 'someone'])->assertUnauthorized();
    }
}
