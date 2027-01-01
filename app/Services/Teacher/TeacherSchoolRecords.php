<?php

namespace App\Services\Teacher;

use App\Models\Teacher;
use App\Models\Teacher\TeacherSchoolBranch;
use App\Support\Teacher\BranchTag;
use App\Support\Teacher\TeacherBranchContext;

/**
 * What each school branch a teacher works in records about them, for the
 * teacher themselves. A branch's own administration sees the same.
 */
class TeacherSchoolRecords
{
    /**
     * The branches the teacher works in now, the one they are in first:
     * [
     *   'school_branch' => BranchTag, 'is_current', 'status' => 'active' | 'inactive',
     *   'activated', 'joined_at' (Y-m-d or null),
     *   'specialties' => [['id', 'specialty_name', 'level_name', 'level_number']] the school lets them teach,
     *   'levels' => [['id', 'name']] they may be given specialties of,
     *   'qualifications' => [['id', 'name', 'field_of_study', 'institution', 'year']],
     *   'courses_count' => the active courses they teach,
     * ]
     */
    public function for(Teacher $teacher): array
    {
        return TeacherBranchContext::memberships($teacher)
            ->sortBy(fn (TeacherSchoolBranch $membership) => $membership->school_branch_id === $teacher->school_branch_id ? 0 : 1)
            ->map(fn (TeacherSchoolBranch $membership) => $this->record($teacher, $membership))
            ->values()
            ->all();
    }

    private function record(Teacher $teacher, TeacherSchoolBranch $membership): array
    {
        $branchId = $membership->school_branch_id;
        $here = Teacher::inBranch($branchId)
            ->withBranchData($branchId, ['specialties', 'levels', 'qualifications'])
            ->findOrFail($teacher->id);
        $here->loadMissing('specialties.level');
        $lessons = app(TeacherLessons::class);

        return [
            'school_branch' => BranchTag::for($branchId),
            'is_current' => $branchId === $teacher->school_branch_id,
            'status' => $membership->status,
            'activated' => $membership->activated,
            'joined_at' => $membership->joined_at?->toDateString(),
            'specialties' => $here->specialties->unique('id')
                ->map(fn ($specialty) => [
                    'id' => $specialty->id,
                    'specialty_name' => $specialty->specialty_name,
                    'level_name' => $specialty->level?->name,
                    'level_number' => $specialty->level?->level,
                ])
                ->sortBy(fn (array $row) => [mb_strtolower((string) $row['specialty_name']), (int) $row['level_number']])
                ->values()->all(),
            'levels' => $here->levels->unique('id')
                ->sortBy(fn ($level) => (int) $level->level)
                ->map(fn ($level) => $level->only(['id', 'name']))
                ->values()->all(),
            'qualifications' => $here->qualifications
                ->map(fn ($qualification) => [
                    'id' => $qualification->pivot->id,
                    'name' => $qualification->name,
                    'field_of_study' => $qualification->pivot->field_of_study,
                    'institution' => $qualification->pivot->institution,
                    'year' => $qualification->pivot->year,
                ])
                ->values()->all(),
            'courses_count' => $lessons->courses($here, $lessons->forTeacher($here))->count(),
        ];
    }
}
