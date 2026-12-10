<?php

namespace Tests\Feature\Student;

use App\Models\Asset\StudentAvatar;
use App\Models\Student;
use App\Services\Asset\StudentAvatarService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StudentAvatarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'filesystems.disks.r2.key' => 'key',
            'filesystems.disks.r2.secret' => 'secret',
            'filesystems.disks.r2.bucket' => 'bucket',
            'filesystems.disks.r2.endpoint' => 'https://r2.example.com',
            'filesystems.disks.r2.url' => 'https://cdn.example.com',
        ]);
        Storage::fake('r2', ['url' => 'https://cdn.example.com']);

        DB::table('school_branches')->insert(['id' => 'branch-1', 'name' => 'Main', 'abbreviation' => 'M', 'school_id' => 'school-1']);
        DB::table('students')->insert([
            'id' => 'stu-1', 'name' => 'Ada Lovelace', 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => 'stu-1@example.com', 'password' => 'secret', 'username' => 'stu-1',
            'school_branch_id' => 'branch-1', 'specialty_id' => 'swe',
            'guardian_id' => 'g', 'student_batch_id' => 'b', 'gender_id' => 'g', 'relationship_id' => 'r', 'student_source_id' => 's',
        ]);
    }

    public function test_an_uploaded_avatar_comes_back_with_its_url(): void
    {
        $avatar = app(StudentAvatarService::class)->uploadAvatar(
            Student::find('stu-1'),
            UploadedFile::fake()->image('me.jpg', 400, 400),
            'branch-1'
        );

        $json = $avatar->toArray();
        $this->assertStringStartsWith('schools/branch-1/students/stu-1/profile/', $json['object_key']);
        $this->assertSame('https://cdn.example.com/' . $json['object_key'], $json['url']);
        Storage::disk('r2')->assertExists($json['object_key']);
    }

    public function test_the_current_avatar_of_a_student_carries_its_url(): void
    {
        DB::table('student_avatars')->insert([
            'id' => 'av-1', 'school_branch_id' => 'branch-1', 'student_id' => 'stu-1',
            'object_key' => 'schools/branch-1/students/stu-1/profile/a.jpg', 'mime_type' => 'image/jpeg',
            'size_bytes' => 10, 'width' => 1, 'height' => 1, 'is_current' => true, 'created_at' => now(),
        ]);

        $avatar = Student::find('stu-1')->currentAvatar;

        $this->assertSame('https://cdn.example.com/schools/branch-1/students/stu-1/profile/a.jpg', $avatar->toArray()['url']);
        $this->assertNull((new StudentAvatar())->url);
    }
}
