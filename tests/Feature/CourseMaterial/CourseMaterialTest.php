<?php

namespace Tests\Feature\CourseMaterial;

use App\Models\CourseMaterial\CourseMaterial;
use App\Models\CourseMaterial\CourseMaterialUpload;
use App\Models\Student;
use App\Models\Teacher;
use App\Services\CourseMaterial\MaterialStorage;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakeMaterialStorage;
use Tests\TestCase;

/**
 * Course materials, from the teacher's phone to the student's.
 *
 * ada teaches Networks (to SWE and CS) and Data (to SWE); fon also teaches
 * Networks, and Ledgers (to ACC). bih teaches Nursing in another school.
 */
class CourseMaterialTest extends TestCase
{
    use \Tests\Concerns\ActivatesStudents;
    use \Tests\Concerns\ActivatesTeachers;
    use \Tests\Concerns\MakesDocuments;
    use RefreshDatabase;

    private FakeMaterialStorage $storage;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-09 09:00:00');
        $this->storage = new FakeMaterialStorage;
        $this->app->instance(MaterialStorage::class, $this->storage);

        DB::table('schools')->insert(['id' => 'school-1', 'name' => 'Bright Future', 'type' => 'university', 'country_id' => 'cm']);
        DB::table('levels')->insert(['id' => 'lvl-1', 'name' => 'Level 100', 'level' => 100, 'program_name' => 'l1', 'level_type_id' => 't']);
        DB::table('genders')->insert(['id' => 'female', 'name' => 'Female']);
        DB::table('semesters')->insert([
            ['id' => 'first', 'name' => 'first semester', 'count' => 1, 'program_name' => 's1'],
            ['id' => 'second', 'name' => 'second semester', 'count' => 2, 'program_name' => 's2'],
        ]);
        DB::table('system_academic_years')->insert([
            ['id' => 'y25', 'name' => '2025/2026', 'year_start' => 2025, 'year_end' => 2026],
            ['id' => 'y26', 'name' => '2026/2027', 'year_start' => 2026, 'year_end' => 2027],
        ]);
        foreach (['branch-1' => ['swe', 'cs', 'acc'], 'branch-2' => ['nur']] as $branch => $specialties) {
            DB::table('school_branches')->insert(['id' => $branch, 'school_id' => 'school-1', 'name' => $branch, 'abbreviation' => $branch]);
            foreach ($specialties as $id) {
                DB::table('specialties')->insert(['id' => $id, 'specialty_name' => $id, 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => $branch, 'department_id' => 'd', 'level_id' => 'lvl-1']);
                DB::table('school_academic_years')->insert(['id' => "25-$id", 'start_date' => '2025-09-01', 'end_date' => '2026-07-31', 'specialty_id' => $id, 'system_academic_year_id' => 'y25', 'school_branch_id' => $branch]);
                DB::table('school_academic_years')->insert(['id' => "26-$id", 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'specialty_id' => $id, 'system_academic_year_id' => 'y26', 'school_branch_id' => $branch]);
                static::insertStudents(['id' => "stu-$id", 'name' => $id, 'first_name' => $id, 'last_name' => 'L', 'email' => "$id@example.test", 'password' => 'x', 'username' => "stu-$id", 'school_branch_id' => $branch, 'specialty_id' => $id, 'guardian_id' => 'g', 'student_batch_id' => 'b', 'gender_id' => 'female', 'relationship_id' => 'r', 'student_source_id' => 's']);
            }
        }
        $this->course('data', 'branch-1', 'second', ['swe'], ['ada']);
        $this->course('net', 'branch-1', 'first', ['swe', 'cs'], ['ada', 'fon']);
        $this->course('ledger', 'branch-1', 'first', ['acc'], ['fon']);
        $this->course('nursing', 'branch-2', 'first', ['nur'], ['bih']);
        foreach (['ada' => 'branch-1', 'fon' => 'branch-1', 'bih' => 'branch-2'] as $id => $branch) {
            DB::table('teachers')->insert(['id' => $id, 'name' => ucfirst($id), 'first_name' => $id, 'last_name' => 'L', 'password' => 'x', 'username' => $id, 'email' => "$id@example.test", 'gender_id' => 'female']);
            $this->worksIn($id, $branch);
        }
        $this->activateTeachers();
        $this->activateStudents();
    }

    private function course(string $id, string $branch, string $semester, array $specialties, array $teachers): void
    {
        DB::table('courses')->insert(['id' => $id, 'course_code' => strtoupper($id), 'course_title' => ucfirst($id), 'credit' => 3, 'semester_id' => $semester, 'school_branch_id' => $branch, 'status' => 'active']);
        foreach ($specialties as $specialty) {
            DB::table('course_specialties')->insert(['id' => "$id-$specialty", 'course_id' => $id, 'specialty_id' => $specialty, 'school_branch_id' => $branch]);
        }
        foreach ($teachers as $teacher) {
            DB::table('teacher_course_preferences')->insert(['id' => "$id-$teacher", 'teacher_id' => $teacher, 'course_id' => $id, 'school_branch_id' => $branch]);
        }
    }

    private function worksIn(string $teacher, string $branch): void
    {
        DB::table('teacher_school_branches')->insert(['id' => "$teacher-$branch", 'teacher_id' => $teacher, 'school_branch_id' => $branch, 'status' => 'active', 'joined_at' => '2026-01-01']);
    }

    /** A request with a real token, as the apps send it. */
    private function as(string $who, string $method, string $path, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $user = str_starts_with($who, 'stu-') ? Student::find($who) : Teacher::find($who);
        $this->withToken($user->createToken('test')->plainTextToken);

        return $this->json($method, "/api/v1/course/$path", $data);
    }

    private function announce(string $body, array $more = []): array
    {
        return ['client_upload_id' => (string) Str::uuid(), 'filename' => 'Week 1.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => strlen($body), ...$more];
    }

    /** Starts an upload and puts a file where its link points; gives the upload's id. */
    private function sent(string $teacher, string $course, ?string $body = null, array $more = [], string $type = 'application/pdf'): string
    {
        $body ??= $this->pdf();
        $upload = $this->as($teacher, 'POST', "teacher/courses/$course/material-uploads", $this->announce($body, $more))->assertCreated()->json('data');
        $this->storage->put(ltrim(parse_url($upload['target']['url'], PHP_URL_PATH), '/'), $body, $type);

        return $upload['id'];
    }

    private function material(string $teacher, string $course, array $more = []): string
    {
        $id = $this->sent($teacher, $course, more: $more);

        return $this->as($teacher, 'POST', "teacher/material-uploads/$id/complete")->assertOk()->json('data.id');
    }

    private function assertRefused(TestResponse $response, int $status, string $code): void
    {
        $response->assertStatus($status);
        $this->assertSame($code, $response->json('message'));
        $this->assertNotEmpty($response->json('errors.description'));
    }

    // ------------------------------------------------------------- uploading

    public function test_a_file_goes_from_the_teacher_to_the_students_of_the_course(): void
    {
        $body = $this->pdf();
        $announced = $this->announce($body, ['title' => ' Introduction ', 'description' => 'Read before class.']);
        $started = $this->as('ada', 'POST', 'teacher/courses/net/material-uploads', $announced)->assertCreated()->json('data');
        $this->assertSame(['PUT', ['Content-Type' => 'application/pdf'], 'pending', null], [$started['target']['method'], $started['target']['headers'], $started['status'], $started['material']]);
        $this->assertSame(now()->addMinutes(15)->toIso8601String(), $started['target']['expires_at']);
        $this->assertDatabaseCount('course_materials', 0);

        $this->storage->put("course-material-uploads/{$started['id']}.pdf", $body, 'application/pdf');
        $material = $this->as('ada', 'POST', "teacher/material-uploads/{$started['id']}/complete")->assertOk()->json('data');
        $this->assertSame(['Introduction', 'Read before class.', 'Week 1.pdf', 'pdf', strlen($body), 'published', true], [$material['title'], $material['description'], $material['filename'], $material['extension'], $material['size_bytes'], $material['status'], $material['can_manage']]);
        $this->assertSame(['id' => 'net', 'code' => 'NET', 'title' => 'Net'], $material['course']);
        $this->assertSame(['2026/2027', 'first semester', 'Ada'], [$material['academic_year']['name'], $material['semester']['name'], $material['uploaded_by']['name']]);
        // Kept where no upload link points, and nothing left behind.
        $kept = "schools/branch-1/courses/net/materials/{$material['id']}.pdf";
        $this->assertSame([$kept], array_keys($this->storage->objects));

        foreach (['stu-swe', 'stu-cs'] as $student) {
            $list = $this->as($student, 'GET', 'student/materials?course_id=net')->assertOk();
            $this->assertSame(1, $list->json('meta.pagination.total'));
            $seen = $list->json('data.0');
            $this->assertSame($material['id'], $seen['id']);
            $this->assertArrayNotHasKey('status', $seen);
            $this->assertStringNotContainsString('schools/', $list->getContent());
            $link = $this->as($student, 'POST', "student/materials/{$seen['id']}/download")->assertOk()->json('data');
            $this->assertStringContainsString($kept, $link['url']);
            $this->assertStringContainsString('until=' . now()->addMinutes(5)->getTimestamp(), $link['url']);
        }
    }

    public function test_only_the_courses_teacher_can_upload(): void
    {
        foreach (['ledger', 'nursing', 'no-such-course'] as $course) {
            $this->assertRefused($this->as('ada', 'POST', "teacher/courses/$course/material-uploads", $this->announce('x')), 404, 'COURSE_NOT_FOUND');
        }
        // Naming another school in the request or the header changes nothing.
        $this->assertRefused($this->as('ada', 'POST', 'teacher/courses/nursing/material-uploads', $this->announce('x', ['school_branch_id' => 'branch-2'])), 404, 'COURSE_NOT_FOUND');
        $this->withHeader('X-School-Branch', 'branch-2');
        $this->as('ada', 'POST', 'teacher/courses/nursing/material-uploads', $this->announce('x'))->assertForbidden();
        $this->flushHeaders();
        $this->as('stu-swe', 'POST', 'teacher/courses/net/material-uploads', $this->announce('x'))->assertForbidden();
        $this->as('stu-swe', 'GET', 'teacher/materials')->assertForbidden();
        $this->assertDatabaseCount('course_material_uploads', 0);
    }

    public function test_a_teacher_uploads_at_each_of_their_schools_without_switching(): void
    {
        $this->worksIn('ada', 'branch-2');
        DB::table('teacher_course_preferences')->insert(['id' => 'n-ada', 'teacher_id' => 'ada', 'course_id' => 'nursing', 'school_branch_id' => 'branch-2']);
        // Not until their account is activated there.
        $this->assertRefused($this->as('ada', 'POST', 'teacher/courses/nursing/material-uploads', $this->announce('x')), 404, 'COURSE_NOT_FOUND');
        $this->activateTeacher('ada', 'branch-2');

        $id = $this->material('ada', 'nursing');
        $this->assertDatabaseHas('course_materials', ['id' => $id, 'school_branch_id' => 'branch-2']);
        $this->material('ada', 'net');
        $this->assertSame(2, $this->as('ada', 'GET', 'teacher/materials')->json('meta.pagination.total'));
        $this->assertSame([$id], array_column($this->as('stu-nur', 'GET', 'student/materials')->json('data'), 'id'));
    }

    public function test_an_upload_stops_when_the_course_is_taken_away(): void
    {
        $id = $this->sent('ada', 'data');
        DB::table('teacher_course_preferences')->where('course_id', 'data')->delete();
        $this->assertRefused($this->as('ada', 'POST', "teacher/material-uploads/$id/complete"), 404, 'COURSE_NOT_FOUND');
        $this->assertDatabaseCount('course_materials', 0);
    }

    public function test_announced_files_must_be_allowed(): void
    {
        config(['course_materials.max_file_mb' => 2]);
        $start = fn (array $more) => $this->as('ada', 'POST', 'teacher/courses/net/material-uploads', $this->announce('x', $more));

        foreach (['setup.exe', 'files.zip', 'film.mp4', 'notes.pdf.exe', 'notes'] as $name) {
            $this->assertRefused($start(['filename' => $name]), 422, 'FILE_TYPE_NOT_ALLOWED');
        }
        $this->assertRefused($start(['mime_type' => 'application/x-msdownload']), 422, 'FILE_TYPE_NOT_ALLOWED');
        $this->assertRefused($start(['filename' => 'slides.pptx']), 422, 'FILE_TYPE_NOT_ALLOWED');
        $this->assertRefused($start(['size_bytes' => 2 * 1024 * 1024 + 1]), 422, 'FILE_TOO_LARGE');
        $start(['size_bytes' => 0])->assertUnprocessable();
        $start(['client_upload_id' => 'me'])->assertUnprocessable();
        $this->assertDatabaseCount('course_material_uploads', 0);
        $start(['size_bytes' => 2 * 1024 * 1024])->assertCreated();
        $this->assertSame(['max_file_size' => 2 * 1024 * 1024, 'extensions' => ['pdf', 'doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx']], $this->as('ada', 'GET', 'teacher/materials')->json('meta.limits'));
    }

    public function test_a_file_name_never_reaches_a_storage_key(): void
    {
        $upload = $this->as('ada', 'POST', 'teacher/courses/net/material-uploads', $this->announce('x', ['filename' => '../../schools/branch-2/Week 1.pdf']))->json('data');
        $saved = CourseMaterialUpload::find($upload['id']);
        $this->assertSame(['Week 1.pdf', 'Week 1', "course-material-uploads/{$upload['id']}.pdf", "schools/branch-1/courses/net/materials/{$upload['id']}.pdf"], [$saved->original_filename, $saved->title, $saved->upload_key, $saved->object_key]);
    }

    public function test_the_file_that_arrived_is_what_counts(): void
    {
        $complete = fn (string $id) => $this->as('ada', 'POST', "teacher/material-uploads/$id/complete");
        $key = fn (string $id) => "course-material-uploads/$id.pdf";

        $id = $this->sent('ada', 'net');
        $this->storage->put($key($id), $this->pdf('a much longer file than announced'), 'application/pdf');
        $this->assertRefused($complete($id), 422, 'FILE_SIZE_MISMATCH');

        $id = $this->sent('ada', 'net', type: 'text/html');
        $this->assertRefused($complete($id), 422, 'FILE_TYPE_MISMATCH');

        $id = $this->sent('ada', 'net', 'MZ this is a program');
        $this->assertRefused($complete($id), 422, 'FILE_CONTENT_MISMATCH');

        // Refused files are deleted, and the upload can't be used again.
        $this->assertSame([], $this->storage->objects);
        $this->storage->put($key($id), 'MZ this is a program', 'application/pdf');
        $this->assertRefused($complete($id), 410, 'UPLOAD_CLOSED');
        $this->assertDatabaseCount('course_materials', 0);
        $this->assertDatabaseHas('course_material_uploads', ['id' => $id, 'status' => 'failed', 'failure_code' => 'FILE_CONTENT_MISMATCH']);
    }

    public function test_a_file_swapped_while_it_is_checked_is_not_kept(): void
    {
        $id = $this->sent('ada', 'net');
        $this->storage->afterDescribe = fn () => $this->storage->put("course-material-uploads/$id.pdf", 'MZ' . substr($this->pdf(), 2), 'application/pdf');
        $this->as('ada', 'POST', "teacher/material-uploads/$id/complete")->assertStatus(503);
        $this->assertDatabaseCount('course_materials', 0);
        // Checked again as it is now.
        $this->assertRefused($this->as('ada', 'POST', "teacher/material-uploads/$id/complete"), 422, 'FILE_CONTENT_MISMATCH');
    }

    public function test_a_file_that_never_arrived_can_be_sent_again(): void
    {
        $announced = $this->announce($this->pdf());
        $first = $this->as('ada', 'POST', 'teacher/courses/net/material-uploads', $announced)->json('data');
        $this->assertRefused($this->as('ada', 'POST', "teacher/material-uploads/{$first['id']}/complete"), 409, 'FILE_NOT_RECEIVED');

        // The same upload, with a new link.
        $this->travel(10)->minutes();
        $again = $this->as('ada', 'POST', 'teacher/courses/net/material-uploads', $announced)->assertCreated()->json('data');
        $this->assertSame($first['id'], $again['id']);
        $this->assertNotSame($first['target']['url'], $again['target']['url']);
        $this->storage->put("course-material-uploads/{$first['id']}.pdf", $this->pdf(), 'application/pdf');
        $this->as('ada', 'POST', "teacher/material-uploads/{$first['id']}/complete")->assertOk();
        $this->assertDatabaseCount('course_material_uploads', 1);

        // But not with another file.
        $this->assertRefused($this->as('ada', 'POST', 'teacher/courses/net/material-uploads', [...$announced, 'size_bytes' => 5]), 409, 'UPLOAD_MISMATCH');
        $this->assertRefused($this->as('ada', 'POST', 'teacher/courses/data/material-uploads', $announced), 409, 'UPLOAD_MISMATCH');
    }

    public function test_finishing_twice_gives_one_material(): void
    {
        $announced = $this->announce($this->pdf());
        $id = $this->as('ada', 'POST', 'teacher/courses/net/material-uploads', $announced)->json('data.id');
        $this->storage->put("course-material-uploads/$id.pdf", $this->pdf(), 'application/pdf');
        // The second request arrives while the first is being checked.
        $this->storage->afterDescribe = function () use ($id, &$meanwhile) {
            $meanwhile = $this->as('ada', 'POST', "teacher/material-uploads/$id/complete");
        };
        $first = $this->as('ada', 'POST', "teacher/material-uploads/$id/complete")->assertOk()->json('data');
        $this->assertRefused($meanwhile, 409, 'UPLOAD_BEING_CHECKED');
        $this->assertSame($first, $this->as('ada', 'POST', "teacher/material-uploads/$id/complete")->assertOk()->json('data'));
        // Starting it again says it is already there.
        $again = $this->as('ada', 'POST', 'teacher/courses/net/material-uploads', $announced)->assertOk()->json('data');
        $this->assertSame([null, $first['id']], [$again['target'], $again['material']['id']]);
        $this->assertDatabaseCount('course_materials', 1);
        $this->assertRefused($this->as('ada', 'DELETE', "teacher/material-uploads/$id"), 409, 'UPLOAD_COMPLETED');
    }

    public function test_a_check_that_crashed_can_be_started_again(): void
    {
        $id = $this->sent('ada', 'net');
        DB::table('course_material_uploads')->where('id', $id)->update(['status' => 'verifying', 'claimed_at' => now()]);
        $this->assertRefused($this->as('ada', 'POST', "teacher/material-uploads/$id/complete"), 409, 'UPLOAD_BEING_CHECKED');
        $this->travel(6)->minutes();
        $this->as('ada', 'POST', "teacher/material-uploads/$id/complete")->assertOk();
    }

    public function test_an_upload_expires(): void
    {
        $announced = $this->announce($this->pdf());
        $id = $this->as('ada', 'POST', 'teacher/courses/net/material-uploads', $announced)->json('data.id');
        $this->storage->put("course-material-uploads/$id.pdf", $this->pdf(), 'application/pdf');
        // The last link never outlives the upload.
        $this->travel(110)->minutes();
        $this->assertSame(now()->addMinutes(10)->toIso8601String(), $this->as('ada', 'POST', 'teacher/courses/net/material-uploads', $announced)->json('data.target.expires_at'));
        $this->travel(11)->minutes();
        $this->assertRefused($this->as('ada', 'POST', "teacher/material-uploads/$id/complete"), 410, 'UPLOAD_CLOSED');
        $this->assertRefused($this->as('ada', 'POST', 'teacher/courses/net/material-uploads', $announced), 410, 'UPLOAD_CLOSED');
    }

    public function test_when_storage_is_down_the_upload_can_be_finished_later(): void
    {
        $id = $this->sent('ada', 'net');
        $this->storage->down = true;
        $this->as('ada', 'POST', "teacher/material-uploads/$id/complete")->assertStatus(503);
        $this->assertDatabaseHas('course_material_uploads', ['id' => $id, 'status' => 'pending']);
        $this->storage->down = false;
        $this->as('ada', 'POST', "teacher/material-uploads/$id/complete")->assertOk();
    }

    public function test_when_the_database_fails_no_file_is_left_and_the_upload_can_be_finished_later(): void
    {
        $id = $this->sent('ada', 'net');
        CourseMaterial::creating(fn () => throw new \RuntimeException('database gone'));
        $this->as('ada', 'POST', "teacher/material-uploads/$id/complete")->assertStatus(500);
        // Only what the teacher sent, to try again with.
        $this->assertSame(["course-material-uploads/$id.pdf"], array_keys($this->storage->objects));
        CourseMaterial::flushEventListeners();
        CourseMaterial::clearBootedModels();
        $this->as('ada', 'POST', "teacher/material-uploads/$id/complete")->assertOk();
        $this->assertDatabaseCount('course_materials', 1);
    }

    public function test_uploads_are_the_teachers_own_and_can_be_cancelled(): void
    {
        $id = $this->sent('ada', 'net');
        $this->assertRefused($this->as('fon', 'POST', "teacher/material-uploads/$id/complete"), 404, 'UPLOAD_NOT_FOUND');
        $this->assertRefused($this->as('fon', 'DELETE', "teacher/material-uploads/$id"), 404, 'UPLOAD_NOT_FOUND');
        $this->as('ada', 'DELETE', "teacher/material-uploads/$id")->assertOk();
        $this->as('ada', 'DELETE', "teacher/material-uploads/$id")->assertOk();
        $this->assertSame([], $this->storage->objects);
        $this->assertRefused($this->as('ada', 'POST', "teacher/material-uploads/$id/complete"), 410, 'UPLOAD_CLOSED');
    }

    public function test_uploading_is_limited(): void
    {
        config(['course_materials.max_open_uploads' => 2]);
        $this->sent('ada', 'net');
        $id = $this->sent('ada', 'net');
        $this->assertRefused($this->as('ada', 'POST', 'teacher/courses/net/material-uploads', $this->announce('x')), 429, 'TOO_MANY_UPLOADS');
        $this->as('ada', 'DELETE', "teacher/material-uploads/$id")->assertOk();
        $this->as('ada', 'POST', 'teacher/courses/net/material-uploads', $this->announce('x'))->assertCreated();
        for ($i = 0; $i < 40; $i++) {
            $last = $this->as('ada', 'DELETE', "teacher/material-uploads/$id");
        }
        $last->assertTooManyRequests();
        // Per person.
        $this->as('fon', 'POST', 'teacher/courses/net/material-uploads', $this->announce('x'))->assertCreated();
    }

    // ------------------------------------------------- managing and reading

    public function test_only_the_uploader_changes_a_material(): void
    {
        $id = $this->material('ada', 'net');
        $edit = $this->as('ada', 'PATCH', "teacher/materials/$id", ['title' => 'Week one', 'description' => null, 'course_id' => 'ledger', 'object_key' => 'x', 'school_branch_id' => 'branch-2'])->assertOk()->json('data');
        $this->assertSame(['Week one', null, 'net'], [$edit['title'], $edit['description'], $edit['course']['id']]);
        $this->assertDatabaseHas('course_materials', ['id' => $id, 'school_branch_id' => 'branch-1', 'object_key' => "schools/branch-1/courses/net/materials/$id.pdf"]);
        $this->as('ada', 'PATCH', "teacher/materials/$id", ['title' => ''])->assertUnprocessable();

        // fon also teaches the course: sees it, can open it, can't change it.
        $this->assertFalse($this->as('fon', 'GET', "teacher/materials/$id")->assertOk()->json('data.can_manage'));
        $this->as('fon', 'POST', "teacher/materials/$id/download")->assertOk();
        $this->assertRefused($this->as('fon', 'PATCH', "teacher/materials/$id", ['title' => 'Mine']), 403, 'NOT_YOUR_MATERIAL');
        $this->assertRefused($this->as('fon', 'DELETE', "teacher/materials/$id"), 403, 'NOT_YOUR_MATERIAL');
        // Another school doesn't even learn it exists.
        foreach ([['GET', ''], ['PATCH', ''], ['DELETE', ''], ['POST', '/download']] as [$method, $end]) {
            $this->assertRefused($this->as('bih', $method, "teacher/materials/$id$end", ['title' => 'x']), 404, 'MATERIAL_NOT_FOUND');
        }
        $this->assertDatabaseHas('course_materials', ['id' => $id, 'title' => 'Week one', 'deleted_at' => null]);
    }

    public function test_the_teachers_courses_say_what_has_been_added(): void
    {
        $materials = fn (string $who) => collect($this->as($who, 'GET', 'teacher/courses')->assertOk()->json('data'))
            ->flatMap(fn ($group) => $group['courses'])->pluck('materials', 'id')->all();
        $none = ['count' => 0, 'hidden_count' => 0, 'last_added_at' => null];
        $this->assertEquals(['net' => $none, 'data' => $none], $materials('ada'));

        $this->material('ada', 'net');
        $this->travel(1)->days();
        $this->material('ada', 'net', ['publish' => false]);
        $last = now()->toIso8601String();
        $deleted = $this->material('ada', 'data');
        $this->as('ada', 'DELETE', "teacher/materials/$deleted")->assertOk();
        $this->assertEquals(['net' => ['count' => 2, 'hidden_count' => 1, 'last_added_at' => $last], 'data' => $none], $materials('ada'));
        // A colleague doesn't learn of the hidden one.
        $this->assertSame([1, 0], [$materials('fon')['net']['count'], $materials('fon')['net']['hidden_count']]);
        $this->assertEquals(['nursing' => $none], $materials('bih'));
    }

    public function test_drafts_are_the_uploaders_until_published(): void
    {
        $id = $this->material('ada', 'net', ['publish' => false]);
        $this->assertSame('draft', $this->as('ada', 'GET', "teacher/materials/$id")->json('data.status'));
        $this->assertRefused($this->as('fon', 'GET', "teacher/materials/$id"), 404, 'MATERIAL_NOT_FOUND');
        $this->assertSame([], $this->as('stu-swe', 'GET', 'student/materials')->json('data'));
        $this->assertRefused($this->as('stu-swe', 'GET', "student/materials/$id"), 404, 'MATERIAL_NOT_FOUND');
        $this->assertRefused($this->as('stu-swe', 'POST', "student/materials/$id/download"), 404, 'MATERIAL_NOT_FOUND');

        $this->as('ada', 'PATCH', "teacher/materials/$id", ['published' => true])->assertOk();
        $this->as('stu-swe', 'POST', "student/materials/$id/download")->assertOk();
        $this->as('ada', 'PATCH', "teacher/materials/$id", ['published' => false])->assertOk();
        $this->assertRefused($this->as('stu-swe', 'POST', "student/materials/$id/download"), 404, 'MATERIAL_NOT_FOUND');
    }

    public function test_students_only_reach_their_own_courses(): void
    {
        $id = $this->material('ada', 'data');
        foreach (['stu-cs', 'stu-acc', 'stu-nur'] as $student) {
            $this->assertSame([], $this->as($student, 'GET', 'student/materials')->json('data'));
            $this->assertSame([], $this->as($student, 'GET', 'student/materials?course_id=data')->json('data'));
            $this->assertRefused($this->as($student, 'GET', "student/materials/$id"), 404, 'MATERIAL_NOT_FOUND');
            $this->assertRefused($this->as($student, 'POST', "student/materials/$id/download"), 404, 'MATERIAL_NOT_FOUND');
        }
        // A student moved to another branch keeps nothing, even with the same class id.
        DB::table('student_enrollments')->where('student_id', 'stu-swe')->update(['school_branch_id' => 'branch-2']);
        $this->activateStudent('stu-swe', 'branch-2');
        $this->assertRefused($this->as('stu-swe', 'POST', "student/materials/$id/download"), 404, 'MATERIAL_NOT_FOUND');
        $this->as('ada', 'GET', 'student/materials')->assertForbidden();
        DB::table('students')->where('id', 'stu-cs')->update(['dropout_status' => true]);
        $this->as('stu-cs', 'GET', 'student/materials')->assertForbidden();
        DB::table('courses')->where('id', 'data')->update(['status' => 'inactive']);
        $this->assertRefused($this->as('ada', 'GET', "teacher/materials/$id"), 404, 'MATERIAL_NOT_FOUND');
    }

    public function test_the_list_can_be_narrowed_and_paged(): void
    {
        $net = $this->material('ada', 'net', ['title' => 'Topologies 100%']);
        $this->travel(1)->minutes();
        $data = $this->material('ada', 'data', ['title' => 'Trees', 'publish' => false]);
        $this->travel(1)->minutes();
        $fon = $this->material('fon', 'net', ['title' => 'Routing']);
        DB::table('course_materials')->where('id', $net)->update(['system_academic_year_id' => 'y25']);
        $ids = fn (string $query, string $who = 'ada') => array_column($this->as($who, 'GET', "teacher/materials?$query")->assertOk()->json('data'), 'id');

        $this->assertSame([$fon, $data, $net], $ids(''));
        $this->assertSame([$fon, $net], $ids('course_id=net'));
        $this->assertSame([$data], $ids('semester_id=second'));
        $this->assertSame([$net], $ids('academic_year_id=y25'));
        $this->assertSame([$data], $ids('status=draft'));
        $this->assertSame([$data, $net], $ids('mine=1'));
        $this->assertSame([$net], $ids('search=100%25'));
        $this->assertSame([], $ids('type=docx'));
        $this->assertSame([$data], $ids('per_page=1&page=2'));
        $this->as('ada', 'GET', 'teacher/materials?per_page=500')->assertUnprocessable();
        $this->assertRefused($this->as('ada', 'GET', 'teacher/materials?course_id=ledger'), 404, 'COURSE_NOT_FOUND');

        DB::enableQueryLog();
        $ids('');
        $few = count(DB::getQueryLog());
        foreach (range(1, 5) as $i) {
            $this->material('ada', 'net');
        }
        DB::flushQueryLog();
        $ids('');
        $this->assertCount($few, DB::getQueryLog(), 'The list must not query per material.');
    }

    public function test_deleting_takes_the_file_too(): void
    {
        $id = $this->material('ada', 'net');
        $this->as('ada', 'DELETE', "teacher/materials/$id")->assertOk();
        $this->assertSame([], $this->storage->objects);
        $this->assertSoftDeleted('course_materials', ['id' => $id]);
        $this->assertRefused($this->as('stu-swe', 'POST', "student/materials/$id/download"), 404, 'MATERIAL_NOT_FOUND');
        $this->assertRefused($this->as('ada', 'POST', "teacher/materials/$id/download"), 404, 'MATERIAL_NOT_FOUND');
        $this->assertRefused($this->as('ada', 'DELETE', "teacher/materials/$id"), 404, 'MATERIAL_NOT_FOUND');
        // Finishing its upload again does not bring it back.
        $this->assertRefused($this->as('ada', 'POST', "teacher/material-uploads/$id/complete"), 404, 'MATERIAL_NOT_FOUND');
    }

    // ------------------------------------------------------------- clean-up

    public function test_the_cleanup_removes_only_what_is_left_over(): void
    {
        $kept = $this->material('ada', 'net');
        $abandoned = $this->sent('ada', 'net');
        // Copied, then the server stopped before saving the material.
        $crashed = $this->sent('ada', 'net');
        $this->storage->put("schools/branch-1/courses/net/materials/$crashed.pdf", 'x', 'application/pdf');
        DB::table('course_material_uploads')->where('id', $crashed)->update(['status' => 'verifying', 'claimed_at' => now()]);
        // Sent again after it was finished, with the old link.
        $this->storage->put("course-material-uploads/$kept.pdf", 'other', 'application/pdf');
        // Deleted while storage was down.
        $deleted = $this->material('ada', 'net');
        $this->storage->down = true;
        $this->as('ada', 'DELETE', "teacher/materials/$deleted")->assertOk();
        $this->storage->down = false;

        $this->artisan('course-materials:clean')->assertSuccessful();
        $this->assertArrayNotHasKey("schools/branch-1/courses/net/materials/$deleted.pdf", $this->storage->objects);
        $this->assertArrayHasKey("course-material-uploads/$abandoned.pdf", $this->storage->objects);

        $this->travel(4)->hours();
        $this->storage->down = true;
        $this->artisan('course-materials:clean')->assertSuccessful();
        $this->storage->down = false;
        $this->artisan('course-materials:clean')->expectsOutput('Cleaned 4 upload(s) and 0 deleted file(s).')->assertSuccessful();
        $this->assertSame(["schools/branch-1/courses/net/materials/$kept.pdf"], array_keys($this->storage->objects));
        $this->assertSame('expired', CourseMaterialUpload::find($abandoned)->status);

        $this->travel(31)->days();
        $this->artisan('course-materials:clean')->assertSuccessful();
        $this->assertDatabaseCount('course_material_uploads', 0);
        $this->assertDatabaseHas('course_materials', ['id' => $kept]);
    }

    public function test_a_course_with_materials_is_not_deleted(): void
    {
        $this->material('ada', 'net');
        $this->expectExceptionCode(409);
        \App\Support\Deletion\DeletionChecks::course(\App\Models\Courses::find('net'));
    }
}
