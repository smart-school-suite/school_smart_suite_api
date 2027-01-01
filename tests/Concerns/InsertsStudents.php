<?php

namespace Tests\Concerns;

use App\Models\Student\StudentEnrollment;
use Illuminate\Support\Facades\DB;

/**
 * Students and where they study, which are two tables: `students` is who they
 * are, `student_enrollments` their enrolments.
 */
trait InsertsStudents
{
    /**
     * Inserts one student (a row) or several (a list of rows). A row's
     * school_branch_id becomes the student's current enrolment in that branch,
     * in their specialty and academic year; `enrollment_status` sets its status.
     */
    protected static function insertStudents(array $rows): bool
    {
        $rows = array_is_list($rows) ? $rows : [$rows];

        foreach ($rows as $row) {
            $branchId = $row['school_branch_id'] ?? null;
            $status = $row['enrollment_status'] ?? StudentEnrollment::ACTIVE;
            unset($row['school_branch_id'], $row['enrollment_status']);

            DB::table('students')->insert($row);
            if ($branchId !== null) {
                static::enrollStudent($row['id'], $branchId, [
                    'specialty_id' => $row['specialty_id'] ?? null,
                    'school_academic_year_id' => $row['school_academic_year_id'] ?? null,
                    'enrollment_status' => $status,
                ]);
            }
        }

        return true;
    }

    /** Adds an enrolment; by default the student's current one in the branch. */
    protected static function enrollStudent(string $studentId, string $branchId, array $enrollment = []): string
    {
        $id = $enrollment['id'] ?? "enr-{$studentId}-{$branchId}";
        DB::table('student_enrollments')->insert([
            'id' => $id,
            'student_id' => $studentId,
            'school_branch_id' => $branchId,
            'enrollment_status' => StudentEnrollment::ACTIVE,
            'enrolled_at' => now()->subYear(),
            'created_at' => now(),
            'updated_at' => now(),
            ...array_filter($enrollment, fn($value) => $value !== null),
            'id' => $id,
        ]);

        return $id;
    }
}
