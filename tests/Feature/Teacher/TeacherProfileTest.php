<?php

namespace Tests\Feature\Teacher;

use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The teacher app's profile: the photo, and what each school records about the teacher. */
class TeacherProfileTest extends TestCase
{
    use \Tests\Concerns\ActivatesTeachers;
    use RefreshDatabase;

    private const UPLOAD = '/api/v1/school-asset/teacher-avatar/upload';
    private const REMOVE = '/api/v1/school-asset/teacher-avatar/remove';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['key', 'secret', 'bucket'] as $name) {
            config(["filesystems.disks.r2.$name" => $name]);
        }
        config(['filesystems.disks.r2.endpoint' => 'https://r2.example.com', 'filesystems.disks.r2.url' => 'https://cdn.example.com']);
        Storage::fake('r2');

        DB::table('schools')->insert(['id' => 'school-1', 'name' => 'Bright Future', 'type' => 'university', 'country_id' => 'cm']);
        DB::table('levels')->insert([
            ['id' => 'l1', 'name' => 'Level 100', 'level' => 100, 'program_name' => 'l1', 'level_type_id' => 't'],
            ['id' => 'l2', 'name' => 'Level 200', 'level' => 200, 'program_name' => 'l2', 'level_type_id' => 't'],
        ]);
        DB::table('qualifications')->insert(['id' => 'msc', 'name' => 'Master of Science', 'abbreviation' => 'MSc', 'level' => 7]);
        DB::table('teachers')->insert(['id' => 'tea-1', 'name' => 'Ada L', 'first_name' => 'Ada', 'last_name' => 'L', 'password' => 'x', 'username' => 'ada', 'email' => 'ada@example.test', 'gender_id' => 'f']);
        foreach (['branch-1' => 'active', 'branch-2' => 'inactive', 'branch-3' => 'active'] as $branch => $status) {
            DB::table('school_branches')->insert(['id' => $branch, 'school_id' => 'school-1', 'name' => "Name $branch", 'abbreviation' => 'B']);
            DB::table('teacher_school_branches')->insert(['id' => "m-$branch", 'teacher_id' => 'tea-1', 'school_branch_id' => $branch, 'status' => $status, 'joined_at' => '2026-01-05', 'left_at' => $branch === 'branch-3' ? '2026-06-01' : null]);
        }
        foreach ([['swe2', 'Software', 'l2', 'branch-1'], ['swe1', 'Software', 'l1', 'branch-1'], ['acc', 'Accounting', 'l1', 'branch-1'], ['nur', 'Nursing', 'l1', 'branch-2']] as [$id, $name, $level, $branch]) {
            DB::table('specialties')->insert(['id' => $id, 'specialty_name' => $name, 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => $branch, 'department_id' => 'd', 'level_id' => $level]);
            DB::table('teacher_specialty_preferences')->insert(['id' => "p-$id", 'teacher_id' => 'tea-1', 'specialty_id' => $id, 'school_branch_id' => $branch]);
        }
        DB::table('teacher_levels')->insert(['id' => 'tl', 'teacher_id' => 'tea-1', 'level_id' => 'l1', 'school_branch_id' => 'branch-1']);
        DB::table('teacher_qualifications')->insert(['id' => 'tq', 'teacher_id' => 'tea-1', 'qualification_id' => 'msc', 'school_branch_id' => 'branch-1', 'field_of_study' => 'Computing', 'year' => '2018', 'institution' => 'Buea']);
        $this->activateTeachers();

        $teacher = Teacher::find('tea-1');
        Sanctum::actingAs($teacher);
        $this->actingAs($teacher, 'teacher');
    }

    public function test_each_school_lists_only_what_it_records(): void
    {
        $schools = $this->getJson('/api/v1/auth/teacher/schools')->assertOk()->json('data');

        $this->assertSame(['branch-1', 'branch-2'], array_column(array_column($schools, 'school_branch'), 'id'));
        [$one, $two] = $schools;
        $this->assertSame([true, 'active', true, '2026-01-05', 0], [$one['is_current'], $one['status'], $one['activated'], $one['joined_at'], $one['courses_count']]);
        $this->assertSame(['acc', 'swe1', 'swe2'], array_column($one['specialties'], 'id'));
        $this->assertSame([['id' => 'l1', 'name' => 'Level 100']], $one['levels']);
        $this->assertSame([['id' => 'tq', 'name' => 'Master of Science', 'field_of_study' => 'Computing', 'institution' => 'Buea', 'year' => '2018']], $one['qualifications']);
        $this->assertSame(['inactive', ['nur'], [], []], [$two['status'], array_column($two['specialties'], 'id'), $two['levels'], $two['qualifications']]);
    }

    public function test_the_photo_is_uploaded_shown_and_removed(): void
    {
        $key = $this->upload(UploadedFile::fake()->image('me.webp', 400, 400)->size(4000))->assertOk()->json('data.object_key');
        $this->assertStringStartsWith('schools/branch-1/teachers/tea-1/profile/', $key);
        Storage::disk('r2')->assertExists($key);
        $this->getJson('/api/v1/auth/teacher/me')->assertJsonPath('data.current_avatar.object_key', $key);

        $this->deleteJson(self::REMOVE)->assertOk()->assertJsonPath('status', 'success');
        Storage::disk('r2')->assertMissing($key);
        $this->getJson('/api/v1/auth/teacher/me')->assertJsonPath('data.current_avatar', null);
    }

    public function test_only_images_up_to_five_megabytes(): void
    {
        $this->upload(UploadedFile::fake()->create('me.pdf', 10, 'application/pdf'))->assertUnprocessable();
        $this->upload(UploadedFile::fake()->image('me.jpg')->size(6000))->assertUnprocessable();
    }

    public function test_a_photo_changes_three_times_in_thirty_days_but_can_always_be_added(): void
    {
        foreach (range(1, 4) as $i) {
            $this->upload()->assertOk();
        }
        $this->upload()->assertUnprocessable();
        $this->deleteJson(self::REMOVE)->assertOk();
        $this->upload()->assertOk();
    }

    private function upload(?UploadedFile $picture = null)
    {
        return $this->post(self::UPLOAD, ['picture' => $picture ?? UploadedFile::fake()->image('me.jpg', 50, 50)], ['Accept' => 'application/json']);
    }
}
