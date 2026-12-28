<?php

namespace App\Support\Teacher;

use App\Models\ActivationCodeUsage;
use App\Models\Teacher;

/**
 * A teacher's account activation (their subscription to the teacher app).
 *
 * An activation is an activation_code_usages row: the school redeems an
 * activation code for the teacher, and it runs until expires_at. Unlike a
 * student's, it is not tied to an academic year
 * (see ActivationCodeService::TEACHER_ACTIVATION_DAYS).
 *
 * It counts in the branch whose code was redeemed, so these methods need a
 * teacher loaded for a branch (Teacher::inBranch() or enterBranch()).
 */
class TeacherSubscription
{
    /** The error code the API and the teacher app use for a teacher without an active activation. */
    public const INACTIVE = 'SUBSCRIPTION_INACTIVE';

    public static function activeUsage(Teacher $teacher): ?ActivationCodeUsage
    {
        return ActivationCodeUsage::where('actorable_type', Teacher::class)
            ->where('actorable_id', $teacher->id)
            ->where('school_branch_id', $teacher->school_branch_id)
            ->where('activated_at', '<=', now())
            ->where('expires_at', '>', now())
            ->orderByDesc('expires_at')
            ->first();
    }

    public static function isActive(Teacher $teacher): bool
    {
        return self::activeUsage($teacher) !== null;
    }

    /** The most recent activation, active or not (null if the account was never activated). */
    public static function latestUsage(Teacher $teacher): ?ActivationCodeUsage
    {
        return ActivationCodeUsage::where('actorable_type', Teacher::class)
            ->where('actorable_id', $teacher->id)
            ->where('school_branch_id', $teacher->school_branch_id)
            ->orderByDesc('expires_at')
            ->first();
    }

    /**
     * What the teacher app shows: the current (or else the last) activation.
     * Never the activation code itself, which is the school's to hand out.
     */
    public static function summary(Teacher $teacher): array
    {
        $active = self::activeUsage($teacher);
        $usage = $active ?? self::latestUsage($teacher);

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
        ];
    }

    /** The 403 body sent to a teacher without an active activation. */
    public static function inactiveResponse(Teacher $teacher)
    {
        $summary = self::summary($teacher);
        $description = $summary['status'] === 'expired'
            ? 'Your teacher account activation has expired. Please contact your school administration to activate your account again.'
            : 'Your teacher account has not been activated yet. Please contact your school administration to activate your account.';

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
