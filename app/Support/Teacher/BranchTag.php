<?php

namespace App\Support\Teacher;

use App\Models\Schoolbranches;

/**
 * The school branch a piece of information comes from. The teacher app shows
 * it on every lesson, exam, announcement, event, course and semester.
 */
class BranchTag
{
    /** ['id', 'name', 'abbreviation', 'school_name'], or null for an unknown branch. */
    public static function for(?string $schoolBranchId): ?array
    {
        $branch = $schoolBranchId ? Schoolbranches::with('school:id,name')->find($schoolBranchId) : null;

        return $branch ? [
            'id' => $branch->id,
            'name' => $branch->name,
            'abbreviation' => $branch->abbreviation,
            'school_name' => $branch->school?->name,
        ] : null;
    }
}
