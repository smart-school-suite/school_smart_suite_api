<?php

namespace Tests\Feature\Teacher;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Existing teachers keep their branch, status and start date when branches move to their own table. */
class TeacherBranchMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/02_people/2026_12_28_090000_create_teacher_school_branches_table.php');
    }

    public function test_teachers_keep_their_branch_and_the_change_can_be_undone(): void
    {
        DB::table('school_branches')->insert(['id' => 'b1', 'school_id' => 's', 'name' => 'Main', 'abbreviation' => 'M']);
        $this->migration()->down();
        $this->assertTrue(Schema::hasColumns('teachers', ['school_branch_id', 'status']));

        // The same email twice: two people as far as anyone can tell, so they stay two.
        foreach (['t1' => ['b1', 'active'], 't2' => ['b2', 'inactive']] as $id => [$branch, $status]) {
            DB::table('teachers')->insert([
                'id' => $id, 'school_branch_id' => $branch, 'status' => $status, 'name' => "T $id", 'first_name' => 'T', 'last_name' => $id,
                'username' => $id, 'email' => 'same@example.test', 'password' => 'x', 'gender_id' => 'g', 'created_at' => '2025-01-02 03:04:05',
            ]);
        }

        $this->migration()->up();
        $this->migration()->up(); // Running it again changes nothing.

        $this->assertFalse(Schema::hasColumn('teachers', 'school_branch_id'));
        $this->assertFalse(Schema::hasColumn('teachers', 'status'));
        $this->assertEquals(
            [['t1', 'b1', 'active', '2025-01-02 03:04:05', null], ['t2', 'b2', 'inactive', '2025-01-02 03:04:05', null]],
            DB::table('teacher_school_branches')->orderBy('teacher_id')->get()
                ->map(fn($row) => [$row->teacher_id, $row->school_branch_id, $row->status, $row->joined_at, $row->left_at])->all(),
        );

        $this->migration()->down();
        $this->assertSame(['t1' => 'b1', 't2' => 'b2'], DB::table('teachers')->pluck('school_branch_id', 'id')->all());
        $this->assertSame('inactive', DB::table('teachers')->where('id', 't2')->value('status'));
        $this->migration()->up();
    }

    public function test_nothing_is_dropped_when_a_teacher_cannot_be_moved(): void
    {
        $this->migration()->down();
        foreach (['t1' => 'b1', 't2' => null] as $id => $branch) {
            DB::table('teachers')->insert([
                'id' => $id, 'school_branch_id' => $branch, 'name' => $id, 'first_name' => 'T', 'last_name' => $id,
                'username' => $id, 'email' => "$id@example.test", 'password' => 'x', 'gender_id' => 'g',
            ]);
        }

        try {
            $this->migration()->up();
            $this->fail('The migration should have stopped.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('t2', $e->getMessage());
        }
        $this->assertSame(['t1' => 'b1', 't2' => null], DB::table('teachers')->pluck('school_branch_id', 'id')->all());

        // Once the teacher has a branch, running it again finishes the move.
        DB::table('teachers')->where('id', 't2')->update(['school_branch_id' => 'b2']);
        $this->migration()->up();
        $this->assertSame(['t1' => 'b1', 't2' => 'b2'], DB::table('teacher_school_branches')->pluck('school_branch_id', 'teacher_id')->all());
    }

    public function test_the_seeder_can_run_on_every_deploy(): void
    {
        $this->ensureTeachers(['t1', 't2'], 'b1');
        $before = DB::table('teacher_school_branches')->orderBy('id')->get()->all();

        $this->seed(\Database\Seeders\TeacherSchoolBranchSeeder::class);
        $this->seed(\Database\Seeders\TeacherSchoolBranchSeeder::class);

        $this->assertEquals($before, DB::table('teacher_school_branches')->orderBy('id')->get()->all());
    }

    public function test_a_teacher_has_one_membership_per_branch(): void
    {
        $this->ensureTeachers(['t1'], 'b1');

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        $this->addTeacherToBranch('t1', 'b1', ['id' => 'second']);
    }
}
