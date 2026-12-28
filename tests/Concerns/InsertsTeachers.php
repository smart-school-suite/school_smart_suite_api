<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Teachers and the branches they work in, which are two tables: `teachers` is
 * who they are, `teacher_school_branches` where they work.
 */
trait InsertsTeachers
{
    /** Inserts a teacher; school_branch_id and status become their membership of that branch. */
    protected function seedTeacher(array $teacher): void
    {
        $branchId = $teacher['school_branch_id'] ?? null;
        $status = $teacher['status'] ?? 'active';
        unset($teacher['school_branch_id'], $teacher['status']);

        DB::table('teachers')->insert($teacher);
        if ($branchId !== null) {
            $this->addTeacherToBranch($teacher['id'], $branchId, ['status' => $status]);
        }
    }

    /** Minimal teachers of a branch, for tests that only need them to exist. */
    protected function ensureTeachers(array $ids, string $branchId = 'branch-1'): void
    {
        foreach (array_diff($ids, DB::table('teachers')->whereIn('id', $ids)->pluck('id')->all()) as $id) {
            $this->seedTeacher([
                'id' => $id, 'name' => "Teacher $id", 'first_name' => 'Teacher', 'last_name' => $id, 'username' => $id,
                'email' => "$id@example.test", 'password' => 'x', 'gender_id' => 'g', 'school_branch_id' => $branchId,
            ]);
        }
    }

    protected function addTeacherToBranch(string $teacherId, string $branchId, array $membership = []): void
    {
        DB::table('teacher_school_branches')->insert([
            'id' => "{$teacherId}@{$branchId}",
            'teacher_id' => $teacherId,
            'school_branch_id' => $branchId,
            'status' => 'active',
            'joined_at' => now()->subYear(),
            'created_at' => now(),
            'updated_at' => now(),
            ...$membership,
        ]);
    }
}
