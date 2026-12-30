<?php

namespace App\Services\ExamEvaluation;

use App\Models\Course\CourseSpecialty;
use App\Models\Exam\Exam;
use Illuminate\Support\Collection;

/** The courses an exam (or CA) covers: those its class takes in the exam's semester. */
class ExamCourses
{
    /** The semester the exam is for; without one on its type, the school year's first. */
    public static function semesterId(Exam $exam): ?string
    {
        $exam->loadMissing(['examType', 'schoolYear.schoolSemester']);

        return $exam->examType?->semester_id ?: $exam->schoolYear?->schoolSemester->first()?->semester_id;
    }

    /** @return Collection<int, \App\Models\Courses> */
    public static function of(Exam $exam): Collection
    {
        $semesterId = self::semesterId($exam);
        $exam->loadMissing('schoolYear.specialty');
        if (! $semesterId || ! $exam->schoolYear?->specialty_id) {
            return collect();
        }

        return CourseSpecialty::where('school_branch_id', $exam->school_branch_id)
            ->where('specialty_id', $exam->schoolYear->specialty_id)
            ->whereHas('course', fn ($query) => $query->where('semester_id', $semesterId))
            ->with('course')
            ->get()
            ->pluck('course')
            ->filter()
            ->unique('id')
            ->values();
    }
}
