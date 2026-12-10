<?php

namespace App\Services\SemesterTimetable;

use App\Exceptions\AppException;
use App\Models\SchoolSemester;
use App\Models\Student;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * The weekly timetable a student follows, as the student app shows it.
 *
 * A school semester belongs to a school academic year (one specialty, one
 * year), so a student's semesters are those of their academic year, or,
 * when that is not set, of any academic year of their specialty. The one
 * shown is the semester running today, else the next to start, else the
 * last to end. Its timetable is the active version, once published.
 */
class StudentTimetable
{
    public function __construct(
        private ActivateSemesterTimetableService $activation,
        private SemesterTimetableVersionService $versions,
    ) {}

    /**
     * [
     *   'status' => 'current' | 'upcoming' | 'past' | null,
     *   'school_semester' => the semester details (with semester and
     *       school_year.specialty.level) or null,
     *   'timetable' => ['version' => ..., 'timetable' => [days with slots]] or null,
     * ]
     */
    public function current(object $currentSchool, string $studentId): array
    {
        $student = $this->student($currentSchool, $studentId);
        [$semester, $status] = $this->pick($this->semesters($student));

        if (!$semester) {
            return ['status' => null, 'school_semester' => null, 'timetable' => null];
        }

        return [
            'status' => $status,
            'school_semester' => $semester,
            'timetable' => $this->timetable($currentSchool, $semester),
        ];
    }

    private function student(object $currentSchool, string $studentId): Student
    {
        $student = Student::where('school_branch_id', $currentSchool->id)->find($studentId);

        if (!$student) {
            throw new AppException(
                "Student Not Found",
                404,
                "Student Retrieval Error",
                "The student ID {$studentId} could not be found in this school branch. Please verify the ID.",
                "/students"
            );
        }

        if (empty($student->specialty_id) && empty($student->school_academic_year_id)) {
            throw new AppException(
                "Student Profile Incomplete",
                400,
                "Timetable Matching Failed",
                "The student's specialty is missing, preventing timetable lookup.",
                "/students/profile"
            );
        }

        return $student;
    }

    private function semesters(Student $student): Collection
    {
        return SchoolSemester::where('school_branch_id', $student->school_branch_id)
            ->when(
                $student->school_academic_year_id,
                fn($query) => $query->where('school_year_id', $student->school_academic_year_id),
                fn($query) => $query->whereHas('schoolYear', fn($q) => $q->where('specialty_id', $student->specialty_id)),
            )
            ->with(['schoolYear.specialty.level', 'semester'])
            ->get();
    }

    /** @return array{0: ?SchoolSemester, 1: ?string} */
    private function pick(Collection $semesters): array
    {
        $today = now()->startOfDay();
        // SchoolSemester's casts are misnamed ($cast), so the dates are strings.
        $day = fn($value) => $value ? Carbon::parse($value)->startOfDay() : null;
        $dated = $semesters->map(fn($s) => ['semester' => $s, 'start' => $day($s->start_date), 'end' => $day($s->end_date)]);

        $current = $dated
            ->filter(fn($d) => $d['start'] && $d['end'] && $d['start']->lte($today) && $d['end']->gte($today))
            ->sortByDesc(fn($d) => $d['semester']->timetable_published ? 1 : 0)
            ->first();
        if ($current) {
            return [$current['semester'], 'current'];
        }

        $upcoming = $dated
            ->filter(fn($d) => $d['start'] && $d['start']->gt($today))
            ->sortBy(fn($d) => $d['start']->timestamp)
            ->first();
        if ($upcoming) {
            return [$upcoming['semester'], 'upcoming'];
        }

        $past = $dated
            ->filter(fn($d) => $d['end'] && $d['end']->lt($today))
            ->sortByDesc(fn($d) => $d['end']->timestamp)
            ->first();

        return $past ? [$past['semester'], 'past'] : [null, null];
    }

    private function timetable(object $currentSchool, SchoolSemester $semester): ?array
    {
        if (!$semester->timetable_published) {
            return null;
        }

        $versionId = $this->activation->activeFor($currentSchool, $semester->id)['active_version']['id'] ?? null;

        return $versionId ? $this->versions->getTimetableSlotsVersionId($versionId, $currentSchool) : null;
    }
}
