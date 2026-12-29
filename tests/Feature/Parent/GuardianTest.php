<?php

namespace Tests\Feature\Parent;

use App\Events\Student\StudentRegistered;
use App\Models\Schooladmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use App\Models\Role;
use Tests\TestCase;

/**
 * Guardians: every student needs one, so a guardian with students can't be
 * deleted; the details include each student's programme and relationship.
 */
class GuardianTest extends TestCase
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


    private function guardian(string $id, string $name): void
    {
        DB::table('parents')->insert(['id' => $id, 'name' => $name, 'address' => 'B', 'phone' => '671111111', 'school_branch_id' => 'branch-1']);
    }

    public function test_a_guardian_without_students_is_deleted(): void
    {
        $this->guardian('guardian-2', 'Mary Empty');

        $this->deleteJson('/api/v1/parent/guardian-2')->assertOk();

        $this->assertNull(DB::table('parents')->find('guardian-2'));
    }

    public function test_a_guardian_with_students_cannot_be_deleted(): void
    {
        $this->register()->assertCreated();

        $response = $this->deleteJson('/api/v1/parent/guardian-1')->assertStatus(409);

        $this->assertStringContainsString('Paul Parent is the guardian of 1 student (Jane Doe)', $response->json('errors.description'));
        $this->assertNotNull(DB::table('parents')->find('guardian-1'));
    }

    public function test_bulk_delete_removes_nothing_when_a_guardian_has_students(): void
    {
        $this->register()->assertCreated();
        $this->guardian('guardian-2', 'Mary Empty');

        $this->postJson('/api/v1/parent/bulk-delete', ['parentIds' => [['parent_id' => 'guardian-1'], ['parent_id' => 'guardian-2']]])
            ->assertStatus(409);
        $this->assertSame(2, DB::table('parents')->count());

        $this->postJson('/api/v1/parent/bulk-delete', ['parentIds' => [['parent_id' => 'guardian-2']]])->assertOk();
        $this->assertNull(DB::table('parents')->find('guardian-2'));
    }

    public function test_deleting_a_missing_guardian_is_a_not_found(): void
    {
        $this->deleteJson('/api/v1/parent/nope')->assertNotFound();
    }

    public function test_details_include_the_students_programme_and_relationship(): void
    {
        $this->register()->assertCreated();

        $student = $this->getJson('/api/v1/parent/guardian-1')->assertOk()->json('data.0.student.0');

        $this->assertSame('Jane Doe', $student['name']);
        $this->assertSame('Software Engineering', $student['specialty']['specialty_name']);
        $this->assertSame('Engineering', $student['specialty']['department']['department_name']);
        $this->assertSame('Level 100', $student['specialty']['level']['name']);
        $this->assertSame('Father', $student['relationship']['name']);
    }

    public function test_details_select_only_columns_the_students_table_has(): void
    {
        $this->register()->assertCreated();

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $this->getJson('/api/v1/parent/guardian-1')->assertOk();

        $studentQuery = collect($queries)->first(fn ($sql) => preg_match('/^select .+ from "students"/i', $sql));
        $this->assertNotNull($studentQuery);
        preg_match('/^select (.+?) from "students"/i', $studentQuery, $match);
        preg_match_all('/"([a-z_]+)"/i', $match[1], $columns);

        foreach ($columns[1] as $column) {
            $this->assertTrue(Schema::hasColumn('students', $column), "students.{$column} does not exist");
        }
    }
}
