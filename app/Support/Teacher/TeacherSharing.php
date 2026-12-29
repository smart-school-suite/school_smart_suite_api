<?php

namespace App\Support\Teacher;

use App\Exceptions\AppException;
use App\Models\Schoolbranches;
use App\Models\Teacher;

/**
 * What branches need to know about each other when they share a teacher, and
 * no more: a commitment elsewhere is named after the branch only within the
 * same school. Another institution stays anonymous.
 */
class TeacherSharing
{
    public const ANOTHER_INSTITUTION = 'another institution';

    /** @return array<string, string> branch id => how to name it to people of $schoolBranchId */
    public static function labels(string $schoolBranchId, iterable $otherBranchIds): array
    {
        $ids = collect($otherBranchIds)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $branches = Schoolbranches::whereIn('id', $ids->concat([$schoolBranchId]))->get(['id', 'name', 'school_id'])->keyBy('id');
        $school = $branches->get($schoolBranchId)?->school_id;

        return $ids->mapWithKeys(fn(string $id) => [
            $id => $school && $branches->get($id)?->school_id === $school
                ? "the {$branches->get($id)->name} branch"
                : self::ANOTHER_INSTITUTION,
        ])->all();
    }

    /**
     * Locks the teachers whose time is about to be committed, until the
     * transaction ends, so two branches can't book the same teacher at once.
     *
     * Call it before reading other commitments in the transaction: MySQL
     * keeps showing what was there at the transaction's first read, so
     * reading earlier would miss what the other branch just committed.
     */
    public static function lock(array $teacherIds): void
    {
        $ids = array_values(array_unique(array_filter($teacherIds)));
        if ($ids) {
            // Always in the same order, so two branches can't wait for each other.
            Teacher::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id');
        }
    }

    /** The timetable's people changed between working out whom to lock and locking them. */
    public static function ensureLocked(array $teacherIds, array $lockedIds): void
    {
        if (array_diff(array_filter($teacherIds), $lockedIds)) {
            throw new AppException(
                'The timetable changed while it was being activated.',
                409,
                'Timetable Changed',
                'This timetable was changed at the same moment. Please try again.'
            );
        }
    }

    /** Refuses a timetable that uses teachers who no longer work in the branch. */
    public static function ensureInBranch(string $schoolBranchId, array $teacherIds): void
    {
        $ids = array_values(array_unique(array_filter($teacherIds)));
        $gone = array_diff($ids, Teacher::inBranch($schoolBranchId)->whereIn('id', $ids)->pluck('id')->all());
        if (!$gone) {
            return;
        }

        $names = Teacher::whereIn('id', $gone)->orderBy('name')->pluck('name')->implode(', ');
        throw new AppException(
            'Timetable uses teachers who left the branch.',
            422,
            'Teacher No Longer In This Branch',
            ($names ?: 'A teacher in this timetable') . ' no longer work' . (count($gone) === 1 ? 's' : '') . ' in this branch. Generate the timetable again without them.'
        );
    }
}
