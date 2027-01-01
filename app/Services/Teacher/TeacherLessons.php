<?php

namespace App\Services\Teacher;

use App\Models\AcademicYear\SchoolAcademicYear;
use App\Models\Course\JointCourseSlot;
use App\Models\Courses;
use App\Models\SchoolSemester;
use App\Models\SemesterTimetable\SemesterTimetableSlot;
use App\Models\Specialty;
use App\Models\Teacher;
use App\Models\TeacherCoursePreference;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * What a teacher teaches: their lessons in the published timetables, their
 * courses, and the classes (a specialty and its level) they teach them to.
 */
class TeacherLessons
{
    /**
     * The teacher's weekly lessons in published timetables, one row per
     * lesson. A joint course is on the timetable of every class that shares
     * it, and in the joint course slots: those rows are the same lesson, so
     * they are merged into one with all its classes.
     *
     * Each: slot fields as the student timetable gives them, plus
     *   'classes' => [['school_semester_id', 'specialty_id', 'specialty_name', 'level_name', 'level_number']],
     *   'is_joint' => its course is taught to more than one specialty,
     *   'semester_key' => see semesterKey().
     */
    public function forTeacher(Teacher $teacher): Collection
    {
        $published = fn ($query) => $query->where('timetable_published', true);

        $regular = SemesterTimetableSlot::where('school_branch_id', $teacher->school_branch_id)
            ->where('teacher_id', $teacher->id)
            ->where('break', false)
            ->whereNotNull('course_id')
            ->whereHas('semesterTimetableVersion.schoolSemester', $published)
            ->with(['course.types', 'course.specialties', 'hall.types', 'semesterTimetableVersion.schoolSemester.schoolYear.specialty.level'])
            ->get()
            ->map(fn (SemesterTimetableSlot $slot) => $this->row($slot, $slot->day_of_week, $slot->course, collect([$slot->semesterTimetableVersion?->schoolSemester])));

        $joint = JointCourseSlot::where('school_branch_id', $teacher->school_branch_id)
            ->where('teacher_id', $teacher->id)
            ->whereHas('semesterJointCourse.semesterJointCourseRef.schoolSemester', $published)
            ->with(['hall.types', 'semesterJointCourse.course.types', 'semesterJointCourse.course.specialties', 'semesterJointCourse.semesterJointCourseRef.schoolSemester.schoolYear.specialty.level'])
            ->get()
            ->map(fn (JointCourseSlot $slot) => $this->row(
                $slot,
                $slot->day,
                $slot->semesterJointCourse?->course,
                collect($slot->semesterJointCourse?->semesterJointCourseRef)
                    ->pluck('schoolSemester')
                    ->filter(fn ($semester) => $semester?->timetable_published),
            ));

        return $regular->concat($joint)
            ->filter(fn (array $row) => $row['course_id'] && $row['start_time'] && $row['end_time'])
            ->groupBy(fn (array $row) => implode('|', [$row['semester_key'], $row['day'], $row['course_id'], $row['start_time'], $row['end_time']]))
            ->map(function (Collection $same) {
                // A row with its hall says more than one without.
                $row = $same->first(fn (array $r) => $r['hall_id']) ?? $same->first();
                $row['classes'] = $same->flatMap(fn (array $r) => $r['classes'])->unique('school_semester_id')->values()->all();

                return $row;
            })
            ->sortBy(fn (array $row) => $row['start_time'])
            ->values();
    }

    /**
     * The active courses the teacher teaches: those the school assigned to
     * them and those they have lessons of.
     */
    public function courses(Teacher $teacher, Collection $lessons): Collection
    {
        $ids = TeacherCoursePreference::where('school_branch_id', $teacher->school_branch_id)
            ->where('teacher_id', $teacher->id)
            ->pluck('course_id')
            ->merge($lessons->pluck('course_id'))
            ->unique();

        return Courses::where('school_branch_id', $teacher->school_branch_id)
            ->where('status', 'active')
            ->whereIn('id', $ids)
            ->with(['types', 'semester', 'specialties.level', 'specialties.department'])
            ->orderBy('course_code')
            ->get();
    }

    /** One semester of one school year, the same for every class (and branch) that has it. */
    public static function semesterKey(?SchoolAcademicYear $year, ?string $semesterId): string
    {
        return ($year?->system_academic_year_id ?? $year?->id) . '|' . $semesterId;
    }

    public static function classOf(?Specialty $specialty): array
    {
        return [
            'specialty_id' => $specialty?->id,
            'specialty_name' => $specialty?->specialty_name,
            'level_name' => $specialty?->level?->name,
            'level_number' => $specialty?->level?->level,
        ];
    }

    private function row($slot, ?string $day, ?Courses $course, Collection $semesters): array
    {
        $time = fn ($value) => $value ? Carbon::parse($value)->format('H:i') : null;

        return [
            'id' => $slot->id,
            'day' => strtolower((string) $day),
            'start_time' => $time($slot->start_time),
            'end_time' => $time($slot->end_time),
            'break' => false,
            'course_id' => $course?->id,
            'course_title' => $course?->course_title,
            'course_code' => $course?->course_code,
            'course_types' => $course?->types->pluck('name')->all() ?? [],
            'hall_id' => $slot->hall_id,
            'hall_name' => $slot->hall?->name,
            'hall_types' => $slot->hall?->types->pluck('name')->all() ?? [],
            'hall_location' => $slot->hall?->location,
            'semester_key' => self::semesterKey($semesters->first()?->schoolYear, $semesters->first()?->semester_id),
            'is_joint' => ($course?->specialties->count() ?? 0) > 1,
            'classes' => $semesters->filter()->map(fn (SchoolSemester $semester) => [
                'school_semester_id' => $semester->id,
                ...self::classOf($semester->schoolYear?->specialty),
            ])->values()->all(),
        ];
    }
}
