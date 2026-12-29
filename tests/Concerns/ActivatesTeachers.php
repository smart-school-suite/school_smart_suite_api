<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Teacher routes need an active account activation (see
 * App\Support\Teacher\TeacherSubscription). Tests about something else give
 * their teachers one, running from yesterday to next year.
 */
trait ActivatesTeachers
{
    /** Activate the given teachers, or every teacher in the database without an activation. */
    protected function activateTeachers(?array $ids = null): void
    {
        $teachers = DB::table('teacher_school_branches')
            ->when($ids !== null, fn ($query) => $query->whereIn('teacher_id', $ids))
            ->whereNotIn('teacher_id', DB::table('activation_code_usages')
                ->where('actorable_type', \App\Models\Teacher::class)
                ->select('actorable_id'))
            ->get(['teacher_id', 'school_branch_id']);

        foreach ($teachers as $teacher) {
            $this->activateTeacher($teacher->teacher_id, $teacher->school_branch_id);
        }
    }

    protected function activateTeacher(string $id, ?string $branchId = null, ?string $activatedAt = null, ?string $expiresAt = null): void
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
            'actorable_type' => \App\Models\Teacher::class,
            'school_branch_id' => $branchId ?? 'branch-1',
            'country_id' => 'cm',
            'activation_code_id' => $codeId,
        ]);
    }
}
