<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Teachers can work in several school branches.
 *
 * `teachers` keeps who the teacher is; `teacher_school_branches` says where
 * they work. Every teacher keeps exactly the branch, the active/inactive
 * status and the start date they had. Teachers registered separately in two
 * branches stay two teachers: matching them here would be guessing.
 *
 * Every step checks whether it already ran, because MySQL can't roll back
 * table changes if the migration stops half way.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('teacher_school_branches')) {
            Schema::create('teacher_school_branches', function (Blueprint $table) {
                $table->string('id')->primary();
                $table->string('teacher_id');
                $table->string('school_branch_id');
                $table->enum('status', ['active', 'inactive'])->default('active');
                $table->timestamp('joined_at')->nullable();
                // Set when the teacher leaves the branch. The row stays, so the branch keeps its history.
                $table->timestamp('left_at')->nullable();
                // Earlier periods in this branch, with the courses and specialties the teacher had.
                $table->json('history')->nullable();
                $table->timestamps();

                $table->foreign('teacher_id')->references('id')->on('teachers');
                $table->foreign('school_branch_id')->references('id')->on('school_branches');
                // One row per teacher and branch; it also serves "the branches of a teacher".
                $table->unique(['teacher_id', 'school_branch_id'], 'teacher_school_branches_unique');
                // "The teachers of a branch".
                $table->index(['school_branch_id', 'left_at', 'status', 'teacher_id'], 'teacher_school_branches_branch_index');
            });
        }

        if (Schema::hasColumn('teachers', 'school_branch_id')) {
            $this->copyTeachers();

            $missing = DB::table('teachers')
                ->whereNotExists(fn($query) => $query->from('teacher_school_branches')
                    ->whereColumn('teacher_school_branches.teacher_id', 'teachers.id')
                    ->whereColumn('teacher_school_branches.school_branch_id', 'teachers.school_branch_id'))
                ->count();
            if ($missing > 0) {
                throw new RuntimeException("{$missing} teacher(s) were not copied to teacher_school_branches; teachers was left unchanged.");
            }

            if (collect(Schema::getForeignKeys('teachers'))->contains(fn(array $key) => $key['columns'] === ['school_branch_id'])) {
                Schema::table('teachers', function (Blueprint $table) {
                    $table->dropForeign(['school_branch_id']);
                });
            }
            Schema::table('teachers', function (Blueprint $table) {
                $table->dropColumn('school_branch_id');
            });
        }

        if (Schema::hasColumn('teachers', 'status')) {
            Schema::table('teachers', function (Blueprint $table) {
                $table->dropColumn('status');
            });
        }

        // Registration looks a teacher up by email across branches.
        if (!Schema::hasIndex('teachers', ['email'])) {
            Schema::table('teachers', fn(Blueprint $table) => $table->index('email'));
        }
    }

    public function down(): void
    {
        if (!Schema::hasColumn('teachers', 'school_branch_id')) {
            Schema::table('teachers', function (Blueprint $table) {
                $table->string('school_branch_id')->nullable()->after('id');
                $table->enum('status', ['active', 'inactive'])->default('active');
            });

            // A teacher has room for one branch again: the oldest they still work in, else the last they left.
            DB::table('teachers')->select('id')->chunkById(500, function ($teachers) {
                $rows = DB::table('teacher_school_branches')
                    ->whereIn('teacher_id', $teachers->pluck('id'))
                    ->get()
                    ->groupBy('teacher_id');

                foreach ($rows as $teacherId => $memberships) {
                    $current = $memberships->whereNull('left_at')->sortBy('joined_at')->first();
                    $row = $current ?? $memberships->sortByDesc('left_at')->first();
                    DB::table('teachers')->where('id', $teacherId)->update([
                        'school_branch_id' => $row->school_branch_id,
                        'status' => $current ? $row->status : 'inactive',
                    ]);
                }
            });

            Schema::table('teachers', function (Blueprint $table) {
                $table->foreign('school_branch_id')->references('id')->on('school_branches');
            });
        }

        if (Schema::hasIndex('teachers', ['email'])) {
            Schema::table('teachers', fn(Blueprint $table) => $table->dropIndex(['email']));
        }

        Schema::dropIfExists('teacher_school_branches');
    }

    private function copyTeachers(): void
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
    }
};
