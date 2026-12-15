<?php

namespace App\Services\Semester;

use App\Constant\Enums\SystemState;
use App\Exceptions\AppException;
use App\Models\Courses;
use App\Models\SchoolSemester;
use App\Models\Student;
use Carbon\Carbon;

/**
 * The semesters a student follows, for the student app's Semesters page.
 *
 * A school semester belongs to a school academic year (one specialty, one
 * year), so a student's semesters are those of their academic year, or,
 * when that is not set, of any academic year of their specialty (the same
 * rule as the student timetable). Each comes with its status and the
 * number of active courses and credits the student's specialty has in it.
 */
class StudentSemesters
{
    /**
     * Newest school year first, then by semester order. Each item:
     * [
     *   'id', 'semester_id', 'semester_name', 'semester_count',
     *   'school_year_id', 'school_year', 'school_year_start', 'school_year_end',
     *   'specialty_name', 'level_name', 'level_number',
     *   'start_date', 'end_date' (Y-m-d or null),
     *   'status' => 'upcoming' | 'ongoing' | 'finished' | null,
     *   'is_current' => the semester the app treats as the student's own now,
     *   'timetable_published' => bool,
     *   'courses_count', 'total_credits',
     * ]
     */
    public function forStudent(object $currentSchool, Student $student): array
    {
        if ($student->school_branch_id !== $currentSchool->id) {
            throw new AppException("Student Not Found", 404, "Student Retrieval Error", "This student could not be found in this school branch.", null);
        }

        if (empty($student->specialty_id) && empty($student->school_academic_year_id)) {
            throw new AppException(
                "Student Profile Incomplete",
                400,
                "Semester Lookup Failed",
                "The student's specialty is missing, so their semesters cannot be found.",
                "/students/profile"
            );
        }

        $semesters = SchoolSemester::where('school_branch_id', $currentSchool->id)
            ->when(
                $student->school_academic_year_id,
                fn($query) => $query->where('school_year_id', $student->school_academic_year_id),
                fn($query) => $query->whereHas('schoolYear', fn($q) => $q->where('specialty_id', $student->specialty_id)),
            )
            ->with(['schoolYear.specialty.level', 'schoolYear.systemAcademicYear', 'semester'])
            ->get();

        $specialtyId = $student->specialty_id;
        $courses = $specialtyId
            ? Courses::where('school_branch_id', $currentSchool->id)
                ->where('status', 'active')
                ->whereHas('specialties', fn($q) => $q->where('specialties.id', $specialtyId))
                ->whereIn('semester_id', $semesters->pluck('semester_id')->filter()->unique())
                ->get(['id', 'semester_id', 'credit'])
                ->groupBy('semester_id')
            : collect();

        $today = now()->startOfDay();
        $day = fn($value) => $value ? Carbon::parse($value)->startOfDay() : null;

        $items = $semesters->map(function (SchoolSemester $semester) use ($today, $day, $courses) {
            $start = $day($semester->start_date);
            $end = $day($semester->end_date);
            $status = null;
            if ($start && $today->lt($start)) {
                $status = SystemState::UPCOMING->value;
            } elseif ($start && $end && $today->betweenIncluded($start, $end)) {
                $status = SystemState::ONGOING->value;
            } elseif ($end && $today->gt($end)) {
                $status = SystemState::FINISHED->value;
            }
            $semesterCourses = $courses->get($semester->semester_id, collect());
            $year = $semester->schoolYear;

            return [
                'id' => $semester->id,
                'semester_id' => $semester->semester_id,
                'semester_name' => $semester->semester?->name,
                'semester_count' => $semester->semester?->count,
                'school_year_id' => $semester->school_year_id,
                'school_year' => $year?->systemAcademicYear?->name,
                'school_year_start' => $day($year?->start_date)?->toDateString(),
                'school_year_end' => $day($year?->end_date)?->toDateString(),
                'specialty_name' => $year?->specialty?->specialty_name,
                'level_name' => $year?->specialty?->level?->name,
                'level_number' => $year?->specialty?->level?->level,
                'start_date' => $start?->toDateString(),
                'end_date' => $end?->toDateString(),
                'status' => $status,
                'is_current' => false,
                'timetable_published' => (bool) $semester->timetable_published,
                'courses_count' => $semesterCourses->count(),
                'total_credits' => (int) $semesterCourses->sum('credit'),
            ];
        })
            ->sortBy([
                fn($a, $b) => strcmp($b['school_year_start'] ?? '', $a['school_year_start'] ?? ''),
                fn($a, $b) => ($a['semester_count'] ?? PHP_INT_MAX) <=> ($b['semester_count'] ?? PHP_INT_MAX),
                fn($a, $b) => strcmp($a['start_date'] ?? '', $b['start_date'] ?? ''),
            ])
            ->values()
            ->all();

        // The student's semester now: the one running today, else the next
        // to start, else the last to end (as the student timetable picks).
        $pick = collect($items)->filter(fn($s) => $s['status'] === SystemState::ONGOING->value)->keys()->first()
            ?? collect($items)->filter(fn($s) => $s['status'] === SystemState::UPCOMING->value)->sortBy('start_date')->keys()->first()
            ?? collect($items)->filter(fn($s) => $s['status'] === SystemState::FINISHED->value)->sortByDesc('end_date')->keys()->first();
        if ($pick !== null) {
            $items[$pick]['is_current'] = true;
        }

        return $items;
    }
}
