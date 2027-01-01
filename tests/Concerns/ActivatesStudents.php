<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Student routes need an active account activation (see
 * App\Support\Student\StudentSubscription). Tests about something else give
 * their students one, running from yesterday to next year.
 */
trait ActivatesStudents
{
    /** Activate the given students, or every student in the database without an activation. */
    protected function activateStudents(?array $ids = null): void
    {
        $students = DB::table('students')
            ->when($ids !== null, fn ($query) => $query->whereIn('students.id', $ids))
            ->whereNotIn('students.id', DB::table('activation_code_usages')
                ->where('actorable_type', \App\Models\Student::class)
                ->select('actorable_id'))
            // The branch of each student's current enrolment.
            ->leftJoin('student_enrollments', 'student_enrollments.current_student_id', '=', 'students.id')
            ->get(['students.id', 'student_enrollments.school_branch_id']);

        foreach ($students as $student) {
            $this->activateStudent($student->id, $student->school_branch_id);
        }
    }

    protected function activateStudent(string $id, ?string $branchId = null, ?string $activatedAt = null, ?string $expiresAt = null): void
    {
        $codeId = 'test-code-' . Str::uuid();
        DB::table('activation_codes')->insert([
            'id' => $codeId,
            'code' => strtoupper(Str::random(12)),
            'price' => 0,
            'duration' => 365,
            'expires_at' => now()->addYear(),
            'school_branch_id' => $branchId ?? 'branch-1',
            'country_id' => 'cm',
            'activation_code_type_id' => 'test-type',
        ]);
        DB::table('activation_code_usages')->insert([
            'id' => 'test-usage-' . Str::uuid(),
            'activated_at' => $activatedAt ?? now()->subDay(),
            'expires_at' => $expiresAt ?? now()->addYear(),
            'actorable_id' => $id,
            'actorable_type' => \App\Models\Student::class,
            'school_branch_id' => $branchId ?? 'branch-1',
            'country_id' => 'cm',
            'activation_code_id' => $codeId,
        ]);
    }
}
