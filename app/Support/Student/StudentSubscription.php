<?php

namespace App\Support\Student;

use App\Models\ActivationCodeUsage;
use App\Models\Student;
use App\Services\ActivationCode\StudentActivationYear;

/**
 * A student's account activation (their subscription to the student app).
 *
 * An activation is an activation_code_usages row: the school redeems an
 * activation code for the student for one school academic year, and it runs
 * until expires_at. students.sub_status only mirrors it, so the usage rows
 * are what decides whether the account is active.
 */
class StudentSubscription
{
    /** The error code the API and the student app use for a student without an active activation. */
    public const INACTIVE = 'SUBSCRIPTION_INACTIVE';

    public static function activeUsage(Student $student): ?ActivationCodeUsage
    {
        return self::usages($student)
            ->where('activated_at', '<=', now())
            ->where('expires_at', '>', now())
            ->orderByDesc('expires_at')
            ->first();
    }

    /**
     * The student's activations in the branch they are enrolled in: like a
     * teacher's, an activation is bought for one branch, and one from a
     * branch the student left opens nothing in their new one.
     */
    private static function usages(Student $student)
    {
        return ActivationCodeUsage::where('actorable_type', Student::class)
            ->where('actorable_id', $student->id)
            ->when($student->school_branch_id, fn ($query, $branchId) => $query->where('school_branch_id', $branchId));
    }

    public static function isActive(Student $student): bool
    {
        return self::activeUsage($student) !== null;
    }

    /** The most recent activation, active or not (null if the account was never activated). */
    public static function latestUsage(Student $student): ?ActivationCodeUsage
    {
        return self::usages($student)
            ->orderByDesc('expires_at')
            ->first();
    }

    /**
     * What the student app shows: the current (or else the last) activation.
     * Never the activation code itself, which is the school's to hand out.
     */
    public static function summary(Student $student): array
    {
        $active = self::activeUsage($student);
        $usage = $active ?? self::latestUsage($student);
        $usage?->loadMissing('schoolAcademicYear.systemAcademicYear');

        $status = match (true) {
            (bool) $active => 'active',
            (bool) $usage => 'expired',
            default => 'not_activated',
        };

        return [
            'active' => (bool) $active,
            'status' => $status,
            'activated_at' => $usage?->activated_at?->toIso8601String(),
            'expires_at' => $usage?->expires_at?->toIso8601String(),
            'days_left' => $active ? (int) max(0, now()->startOfDay()->diffInDays($active->expires_at->copy()->startOfDay())) : 0,
            'academic_year' => $usage?->schoolAcademicYear
                ? app(StudentActivationYear::class)->label($usage->schoolAcademicYear)
                : null,
        ];
    }

    /** The 403 body sent to a student without an active activation. */
    public static function inactiveResponse(Student $student)
    {
        $summary = self::summary($student);
        $description = $summary['status'] === 'expired'
            ? 'Your student account activation has expired. Please contact your school administration to activate your account again.'
            : 'Your student account has not been activated yet. Please contact your school administration to activate your account.';

        return response()->json([
            'status' => 'error',
            'message' => self::INACTIVE,
            'data' => ['subscription' => $summary],
            'errors' => [
                'title' => 'Account Not Activated',
                'description' => $description,
                'path' => request()->path(),
            ],
            'meta' => [
                'error_code' => self::INACTIVE,
                'timestamp' => now()->toDateTimeString(),
            ],
        ], 403);
    }
}
