<?php

use App\Models\Student\StudentEnrollment;
use App\Support\Student\StudentEnrollmentBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A student's school branch now comes from their enrolment.
 *
 * Drops students.school_branch_id, and the matricule index built on it
 * (matricules stay unique per branch, checked against the branch's
 * enrolments when a student is created or imported). It first copies any
 * student still missing an enrolment, and stops with `students` unchanged
 * if one still has none, or is enrolled somewhere other than the branch
 * the column names.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('students', 'school_branch_id')) {
            return;
        }

        $backfill = new StudentEnrollmentBackfill();
        $backfill->run();
        $check = $backfill->verify();
        if (!$check['ok']) {
            throw new RuntimeException(sprintf(
                'students.school_branch_id was kept: %d student(s) have no enrolment and %d are not enrolled in their branch. '
                . 'Run `php artisan students:enrollments` for the list. First ids: %s',
                $check['without_enrollment_count'],
                $check['branch_mismatch_count'],
                implode(', ', array_merge($check['without_enrollment'], $check['branch_mismatch'])) ?: '-',
            ));
        }

        if (collect(Schema::getForeignKeys('students'))->contains(fn(array $key) => $key['columns'] === ['school_branch_id'])) {
            Schema::table('students', fn(Blueprint $table) => $table->dropForeign(['school_branch_id']));
        }
        // The indexes built on the column: the matricule one (see above) and the
        // date of birth one, which becomes a plain DOB index.
        foreach (Schema::getIndexes('students') as $index) {
            if (!$index['primary'] && in_array('school_branch_id', $index['columns'], true)) {
                Schema::table('students', fn(Blueprint $table) => $index['unique'] ? $table->dropUnique($index['name']) : $table->dropIndex($index['name']));
            }
        }
        Schema::table('students', fn(Blueprint $table) => $table->dropColumn('school_branch_id'));
        if (!Schema::hasIndex('students', ['DOB'])) {
            Schema::table('students', fn(Blueprint $table) => $table->index('DOB', 'students_dob_index'));
        }
    }

    /**
     * Puts the column back: each student's current enrolment, else the last
     * one they had. Enrolments are kept, so nothing is lost either way.
     */
    public function down(): void
    {
        if (Schema::hasColumn('students', 'school_branch_id')) {
            return;
        }

        Schema::table('students', function (Blueprint $table) {
            $table->string('school_branch_id')->nullable()->after('id');
        });

        DB::table('students')->select('id')->orderBy('id')->chunkById(500, function ($students) {
            $enrollments = DB::table('student_enrollments')
                ->whereIn('student_id', $students->pluck('id'))
                ->get(['student_id', 'school_branch_id', 'enrollment_status', 'enrolled_at'])
                ->groupBy('student_id');

            foreach ($enrollments as $studentId => $rows) {
                $row = $rows->first(fn($row) => in_array($row->enrollment_status, StudentEnrollment::CURRENT, true))
                    ?? $rows->sortByDesc('enrolled_at')->first();
                DB::table('students')->where('id', $studentId)->update(['school_branch_id' => $row->school_branch_id]);
            }
        });

        if (Schema::hasIndex('students', 'students_dob_index')) {
            Schema::table('students', fn(Blueprint $table) => $table->dropIndex('students_dob_index'));
        }
        Schema::table('students', function (Blueprint $table) {
            $table->foreign('school_branch_id')->references('id')->on('school_branches');
            $table->unique(['school_branch_id', 'matricule'], 'students_branch_matricule_unique');
            $table->index(['school_branch_id', 'DOB'], 'students_branch_dob_index');
        });
    }
};
