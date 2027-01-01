<?php

use App\Models\Student\StudentEnrollment;
use App\Support\Student\StudentEnrollmentBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * A student's enrolments: where they study, in which academic year and
 * specialty, and how each enrolment stands.
 *
 * `students` keeps who the student is; `student_enrollments` keeps their
 * periods of study, so a transfer ends one enrolment and starts another
 * instead of moving the student. Every existing student gets the enrolment
 * their row describes (see StudentEnrollmentBackfill); the next migration
 * drops students.school_branch_id only once they all have one.
 *
 * Every step checks whether it already ran, because MySQL can't roll back
 * table changes if the migration stops half way.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('student_enrollments')) {
            try {
                $this->createTable();
            } catch (Throwable $e) {
                // MySQL adds the foreign keys and indexes after creating the table: if one fails,
                // drop what was made, or the next run would find the table and skip it.
                Schema::dropIfExists('student_enrollments');
                throw $e;
            }
        }

        if (StudentEnrollmentBackfill::canCopy()) {
            $report = (new StudentEnrollmentBackfill())->run();
            Log::info('student_enrollments backfill', $report);
        }
    }

    private function createTable(): void
    {
        Schema::create('student_enrollments', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('student_id');
            $table->string('school_branch_id');
            // Empty only for students enrolled before this table, whose year could not be determined.
            $table->string('school_academic_year_id')->nullable();
            $table->string('specialty_id');
            $table->enum('enrollment_status', StudentEnrollment::STATUSES)->default(StudentEnrollment::ACTIVE);
            $table->timestamp('enrolled_at')->nullable();
            // When the enrolment ended: the transfer, completion or withdrawal date.
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            // The student while this enrolment is current (active or suspended), else null. Unique,
            // so a student is never currently enrolled twice; it also finds their current enrolment.
            // Virtual, not stored: MySQL refuses ON DELETE CASCADE on the base column (student_id)
            // of a stored generated column, and indexes a virtual one all the same.
            $table->string('current_student_id')->nullable()->virtualAs(
                "case when enrollment_status in ('" . implode("','", StudentEnrollment::CURRENT) . "') then student_id end"
            );

            $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $table->foreign('school_branch_id')->references('id')->on('school_branches');
            $table->foreign('specialty_id')->references('id')->on('specialties')->cascadeOnDelete();
            $table->foreign('school_academic_year_id')->references('id')->on('school_academic_years')->nullOnDelete();

            $table->unique('current_student_id', 'student_enrollments_one_current');
            // A student's enrolments, oldest first (history, transfers).
            $table->index(['student_id', 'enrolled_at'], 'student_enrollments_student_index');
            // The students of a branch (Student::inBranch()).
            $table->index(['school_branch_id', 'enrollment_status', 'student_id'], 'student_enrollments_branch_index');
            // The students of a specialty in an academic year.
            $table->index(['specialty_id', 'school_academic_year_id', 'enrollment_status'], 'student_enrollments_specialty_index');
        });
    }

    public function down(): void
    {
        // The next migration's rollback puts students.school_branch_id back from these rows first.
        // It can only keep each student's current branch: transfers, completions and withdrawals
        // recorded here would be lost, so this refuses while there are any.
        if (Schema::hasTable('student_enrollments')) {
            $past = DB::table('student_enrollments')->whereNotIn('enrollment_status', StudentEnrollment::CURRENT)->count();
            if ($past > 0) {
                throw new RuntimeException(
                    "student_enrollments holds {$past} past enrolment(s) (transfers, completions, withdrawals) that "
                    . 'dropping it would lose. Roll back only the column migration (migrate:rollback --step=1), '
                    . 'which restores students.school_branch_id and keeps this table, or back up the table and delete them first.'
                );
            }
        }

        Schema::dropIfExists('student_enrollments');
    }
};
