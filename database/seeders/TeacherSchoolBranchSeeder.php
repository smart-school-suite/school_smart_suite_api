<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Moves every teacher's school branch, status and start date from `teachers`
 * to `teacher_school_branches`.
 *
 * The migration that drops the old columns runs this first, and stops with
 * `teachers` unchanged if a single teacher was not copied. Afterwards there is
 * nothing left to copy, and it only reports teachers without a branch. It never
 * changes or repeats a row that exists, so it is safe on every deploy:
 *
 *   php artisan db:seed --class=TeacherSchoolBranchSeeder
 */
class TeacherSchoolBranchSeeder extends Seeder
{
    public function run(): void
    {
        if (!Schema::hasTable('teacher_school_branches')) {
            $this->command?->warn('teacher_school_branches does not exist yet; run the migrations first.');

            return;
        }

        if (Schema::hasColumn('teachers', 'school_branch_id')) {
            $this->copy();
        }

        $teachers = DB::table('teachers')->count();
        $without = DB::table('teachers')
            ->whereNotExists(fn($query) => $query->from('teacher_school_branches')
                ->whereColumn('teacher_school_branches.teacher_id', 'teachers.id'))
            ->count();

        $without === 0
            ? $this->command?->info("All {$teachers} teachers have a school branch.")
            : $this->command?->warn("{$without} of {$teachers} teachers have no school branch.");
    }

    private function copy(): void
    {
        DB::table('teachers')
            ->select(['id', 'school_branch_id', 'status', 'created_at', 'updated_at'])
            ->chunkById(500, function ($teachers) {
                DB::table('teacher_school_branches')->insertOrIgnore($teachers->map(fn($teacher) => [
                    'id' => (string) Str::uuid(),
                    'teacher_id' => $teacher->id,
                    'school_branch_id' => $teacher->school_branch_id,
                    'status' => $teacher->status,
                    'joined_at' => $teacher->created_at,
                    'created_at' => $teacher->created_at,
                    'updated_at' => $teacher->updated_at,
                ])->all());
            });

        $missing = DB::table('teachers')
            ->whereNotExists(fn($query) => $query->from('teacher_school_branches')
                ->whereColumn('teacher_school_branches.teacher_id', 'teachers.id')
                ->whereColumn('teacher_school_branches.school_branch_id', 'teachers.school_branch_id'))
            ->pluck('id');
        if ($missing->isNotEmpty()) {
            throw new RuntimeException(
                "{$missing->count()} teacher(s) were not copied to teacher_school_branches; teachers was left unchanged. First ids: "
                . $missing->take(10)->implode(', ')
            );
        }
    }
}
