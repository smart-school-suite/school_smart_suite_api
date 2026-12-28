<?php

namespace App\Support\Teacher;

use App\Models\ActivationCodeUsage;
use App\Models\Teacher;
use App\Models\Teacher\TeacherSchoolBranch;
use Illuminate\Support\Collection;

/**
 * Which branch a signed-in teacher is acting in.
 *
 * A teacher has one account and can work in several branches. Each request is
 * about one of them: the one named in the X-School-Branch header, checked
 * against their memberships every time, or else their default branch.
 */
class TeacherBranchContext
{
    public const HEADER = 'X-School-Branch';

    /** The error code for a branch the teacher does not work in (any more). */
    public const NOT_A_MEMBER = 'BRANCH_ACCESS_DENIED';

    /**
     * The branches the teacher works in now, the default one first: branches
     * where they are active and activated, then active, then the others, and
     * among those the one they joined first.
     *
     * @return Collection<int, TeacherSchoolBranch> each with an `activated` flag
     */
    public static function memberships(Teacher $teacher): Collection
    {
        $memberships = $teacher->memberships()->current()->get();
        if ($memberships->isEmpty()) {
            return $memberships;
        }

        $activated = ActivationCodeUsage::where('actorable_type', Teacher::class)
            ->where('actorable_id', $teacher->id)
            ->where('activated_at', '<=', now())
            ->where('expires_at', '>', now())
            ->pluck('school_branch_id')
            ->flip();

        return $memberships
            ->each(fn(TeacherSchoolBranch $membership) => $membership->activated = $activated->has($membership->school_branch_id))
            ->sortBy(fn(TeacherSchoolBranch $membership) => [
                $membership->status === 'active' ? 0 : 1,
                $membership->activated ? 0 : 1,
                $membership->joined_at?->getTimestamp() ?? 0,
                $membership->id,
            ])
            ->values();
    }

    /**
     * Puts the teacher in the requested branch, or in their default one when
     * none is requested. False when they don't work there (or anywhere).
     */
    public static function enter(Teacher $teacher, ?string $branchId = null): bool
    {
        $memberships = $branchId === null
            ? self::memberships($teacher)
            : $teacher->memberships()->current()->where('school_branch_id', $branchId)->get();

        if ($memberships->isEmpty()) {
            return false;
        }

        $teacher->enterBranch($memberships->first());

        return true;
    }
}
