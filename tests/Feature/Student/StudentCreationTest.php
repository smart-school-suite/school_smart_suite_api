<?php

namespace Tests\Feature\Student;

use App\Events\Student\StudentRegistered;
use App\Models\Schooladmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use App\Models\Role;
use Tests\TestCase;

/**
 * Adding students: the student source is optional, a matricule is optional
 * but unique in the branch, the full name defaults to "first last", and the
 * creation options feed the add-students drawer.
 */
class StudentCreationTest extends TestCase
{
    use RefreshDatabase;

    private const REGISTER = '/api/v1/auth/student/register';

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Event::fake([StudentRegistered::class]);

        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('levels')->insert(['id' => 'level-1', 'name' => 'Level 100', 'level' => '100', 'program_name' => 'HND', 'level_type_id' => 'lt-1']);
        DB::table('departments')->insert(['id' => 'dept-1', 'department_name' => 'Engineering', 'school_branch_id' => 'branch-1']);
        $specialty = ['registration_fee' => 0, 'school_fee' => 0, 'level_id' => 'level-1', 'department_id' => 'dept-1', 'school_branch_id' => 'branch-1'];
        DB::table('specialties')->insert([
            $specialty + ['id' => 'spec-1', 'specialty_name' => 'Software Engineering', 'status' => 'active'],
            $specialty + ['id' => 'spec-off', 'specialty_name' => 'Closed', 'status' => 'inactive'],
        ]);
        DB::table('parents')->insert(['id' => 'guardian-1', 'name' => 'Paul Parent', 'address' => 'A', 'phone' => '670000000', 'school_branch_id' => 'branch-1']);
        DB::table('student_batches')->insert(['id' => 'batch-1', 'name' => '2026 Intake', 'description' => 'x', 'status' => 'active', 'school_branch_id' => 'branch-1']);
        DB::table('stu_par_relationships')->insert(['id' => 'rel-1', 'name' => 'Father', 'status' => 'active']);
        DB::table('genders')->insert(['id' => 'gender-1', 'name' => 'Female', 'status' => 'active']);
        DB::table('student_sources')->insert(['id' => 'source-1', 'name' => 'Website', 'description' => 'Online', 'status' => 'active']);
        DB::table('school_admins')->insert([
            'id' => 'admin-1', 'first_name' => 'A', 'last_name' => 'A', 'name' => 'A', 'email' => 'admin@x.com',
            'password' => 'x', 'username' => 'admin', 'school_branch_id' => 'branch-1',
        ]);

        Role::create(['name' => 'student', 'guard_name' => 'student']);

        $admin = Schooladmin::find('admin-1');
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');
    }

    private function register(array $overrides = [])
    {
        return $this->postJson(self::REGISTER, $overrides + [
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => 'jane.doe@gmail.com',
            'specialty_id' => 'spec-1',
            'guardian_id' => 'guardian-1',
            'student_batch_id' => 'batch-1',
            'relationship_id' => 'rel-1',
            'gender_id' => 'gender-1',
            'DOB' => '2008-05-14',
        ]);
    }

    public function test_a_student_can_be_added_without_a_source_or_full_name(): void
    {
        $this->register()->assertCreated();

        $student = DB::table('students')->where('email', 'jane.doe@gmail.com')->first();
        $this->assertSame('Jane Doe', $student->name);
        $this->assertNull($student->student_source_id);
        $this->assertNull($student->matricule);
    }

    public function test_a_matricule_is_optional_but_unique_in_the_school(): void
    {
        $this->register(['matricule' => ' ub26s001 '])->assertCreated();
        $this->assertSame('UB26S001', DB::table('students')->where('email', 'jane.doe@gmail.com')->value('matricule'));

        $this->register(['first_name' => 'John', 'email' => 'john@gmail.com', 'matricule' => 'UB26S001'])
            ->assertStatus(409)
            ->assertJsonPath('errors.title', 'Matricule Already Used');

        // Several students without a matricule are fine.
        $this->register(['first_name' => 'John', 'email' => 'john@gmail.com', 'matricule' => ''])->assertCreated();
        $this->register(['first_name' => 'Mary', 'email' => 'mary@gmail.com', 'student_source_id' => 'source-1'])->assertCreated();
        $this->assertSame(2, DB::table('students')->whereNull('matricule')->count());
    }

    public function test_the_matricule_can_be_changed_or_cleared_but_not_taken(): void
    {
        $this->register(['matricule' => 'A1'])->assertCreated();
        $this->register(['first_name' => 'John', 'email' => 'john@gmail.com', 'matricule' => 'B2'])->assertCreated();
        $john = DB::table('students')->where('matricule', 'B2')->value('id');

        $this->putJson("/api/v1/student/{$john}", ['matricule' => 'a1'])->assertStatus(409);
        $this->putJson("/api/v1/student/{$john}", ['matricule' => 'C3'])->assertOk();
        $this->assertSame('C3', DB::table('students')->where('id', $john)->value('matricule'));
        $this->putJson("/api/v1/student/{$john}", ['matricule' => ''])->assertOk();
        $this->assertNull(DB::table('students')->where('id', $john)->value('matricule'));
    }

    public function test_the_creation_options_list_what_the_drawer_needs(): void
    {
        $this->register(['matricule' => 'A1', 'email' => 'Jane@School.cm'])->assertCreated();

        $options = $this->getJson('/api/v1/student/creation-options')->assertOk()->json('data');

        $this->assertSame(['spec-1'], collect($options['specialties'])->pluck('id')->all());
        $this->assertSame(1, $options['specialties'][0]['students_count']);
        $this->assertSame('Level 100', $options['specialties'][0]['level_name']);
        $this->assertSame(['batch-1'], collect($options['batches'])->pluck('id')->all());
        $this->assertSame('670000000', $options['guardians'][0]['phone']);
        $this->assertSame(['source-1'], collect($options['sources'])->pluck('id')->all());
        $this->assertSame(['jane@school.cm'], $options['taken']['emails']);
        $this->assertSame(['A1'], $options['taken']['matricules']);
        // The school's own domain comes first, then the common providers.
        $this->assertSame('school.cm', $options['email_domains'][0]);
        $this->assertContains('gmail.com', $options['email_domains']);
        $this->assertContains('icloud.com', $options['email_domains']);
    }

    public function test_student_details_include_the_department_and_current_avatar(): void
    {
        $this->register(['matricule' => 'UB26S001'])->assertCreated();
        $id = DB::table('students')->where('email', 'jane.doe@gmail.com')->value('id');
        DB::table('student_avatars')->insert([
            'id' => 'av-1', 'school_branch_id' => 'branch-1', 'student_id' => $id,
            'object_key' => 'schools/branch-1/students/a.jpg', 'mime_type' => 'image/jpeg',
            'size_bytes' => 10, 'width' => 1, 'height' => 1, 'is_current' => true, 'created_at' => now(),
        ]);

        $details = $this->getJson("/api/v1/student/{$id}")->assertOk()->json('data');

        $this->assertSame('Engineering', $details['specialty']['department']['department_name']);
        $this->assertSame('Level 100', $details['specialty']['level']['name']);
        $this->assertSame('schools/branch-1/students/a.jpg', $details['current_avatar']['object_key']);
        $this->assertSame('UB26S001', $details['matricule']);
    }

    public function test_a_date_of_birth_is_required_and_must_be_in_the_past(): void
    {
        $this->register(['DOB' => null])->assertStatus(422)->assertJsonValidationErrors(['DOB' => 'Date of birth is required.']);
        $this->register(['DOB' => now()->addDay()->toDateString()])->assertStatus(422)->assertJsonValidationErrors(['DOB' => 'Date of birth must be in the past.']);
        $this->register(['DOB' => '1899-12-31'])->assertStatus(422)->assertJsonValidationErrors('DOB');
        $this->register(['DOB' => 'not a date'])->assertStatus(422)->assertJsonValidationErrors('DOB');
        $this->assertSame(0, DB::table('students')->count());

        $this->register()->assertCreated();
        $this->assertSame('2008-05-14', substr((string) DB::table('students')->value('DOB'), 0, 10));
    }

    public function test_an_admin_can_correct_the_date_of_birth_but_not_clear_it(): void
    {
        $this->register()->assertCreated();
        $id = DB::table('students')->value('id');

        $this->putJson("/api/v1/student/{$id}", ['DOB' => '2007-11-02'])->assertOk();
        $this->assertSame('2007-11-02', substr((string) DB::table('students')->where('id', $id)->value('DOB'), 0, 10));

        $this->putJson("/api/v1/student/{$id}", ['DOB' => null])->assertStatus(422)->assertJsonValidationErrors('DOB');
        $this->putJson("/api/v1/student/{$id}", ['DOB' => now()->addYear()->toDateString()])->assertStatus(422);
        $this->assertSame('2007-11-02', substr((string) DB::table('students')->where('id', $id)->value('DOB'), 0, 10));
    }

    public function test_an_update_saves_only_the_fields_it_validates(): void
    {
        $this->register()->assertCreated();
        $id = DB::table('students')->value('id');

        $this->putJson("/api/v1/student/{$id}", ['first_name' => 'Janet', 'status' => 'inactive', 'sub_status' => 'subscribed'])->assertOk();

        $student = DB::table('students')->where('id', $id)->first();
        $this->assertSame(['Janet', 'active', 'pending'], [$student->first_name, $student->status, $student->sub_status]);
    }
}
