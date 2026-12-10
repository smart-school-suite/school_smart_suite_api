<?php

namespace App\Services\SemesterTimetable;

use App\Exceptions\AppException;
use App\Models\Courses;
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
        private TimetableRequestPayload $requests,
    ) {}

    /**
     * [
     *   'status' => 'current' | 'upcoming' | 'past' | null,
     *   'school_semester' => the semester details (with semester and
     *       school_year.specialty.level) or null,
     *   'timetable' => [
     *       'version' => ...,
     *       'timetable' => [days with slots],
     *       'school_days' => [['day', 'start_time', 'end_time']] from the
     *           operational period the timetable was generated with, or null,
     *   ] or null,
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
            'timetable' => $this->markJointCourses(
                $this->timetable($currentSchool, $semester),
                $student->specialty_id ?? $semester->schoolYear?->specialty_id,
            ),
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

        if (!$versionId) {
            return null;
        }

        $timetable = $this->versions->getTimetableSlotsVersionId($versionId, $currentSchool);
        $request = $this->requests->forVersion($currentSchool->id, $versionId);

        return [...$timetable, 'school_days' => self::schoolDays($request['operational_period'] ?? null)];
    }

    /**
     * When the school day starts and ends, for each operational day, with
     * the period's day exceptions applied (a day that ends early, say).
     * Null when the period is missing or unusable.
     */
    public static function schoolDays(?array $period): ?array
    {
        $start = $period['start_time'] ?? null;
        $end = $period['end_time'] ?? null;
        $days = $period['operational_days'] ?? null;
        if (!self::isTime($start) || !self::isTime($end) || !is_array($days) || !$days) {
            return null;
        }

        $exceptions = collect($period['day_exceptions'] ?? [])
            ->filter(fn($e) => is_array($e) && isset($e['day']) && self::isTime($e['start_time'] ?? null) && self::isTime($e['end_time'] ?? null))
            ->keyBy(fn($e) => strtolower($e['day']));

        $order = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

        return collect($days)
            ->map(fn($day) => strtolower((string) $day))
            ->filter(fn($day) => in_array($day, $order, true))
            ->unique()
            ->sortBy(fn($day) => array_search($day, $order, true))
            ->map(fn($day) => [
                'day' => $day,
                'start_time' => substr($exceptions[$day]['start_time'] ?? $start, 0, 5),
                'end_time' => substr($exceptions[$day]['end_time'] ?? $end, 0, 5),
            ])
            ->values()
            ->all();
    }

    private static function isTime($value): bool
    {
        return is_string($value) && preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $value) === 1;
    }

    /**
     * Adds to each lesson `is_joint` (its course is taught to more than one
     * specialty) and `shared_specialties` (the other specialties, with their
     * level), the same rule the student's course list uses.
     */
    private function markJointCourses(?array $timetable, ?string $specialtyId): ?array
    {
        if (!$timetable) {
            return null;
        }

        $days = collect($timetable['timetable']);
        $courseIds = $days->flatMap(fn($day) => collect($day['slots'])->pluck('course_id'))->filter()->unique()->values();
        $shared = Courses::whereIn('id', $courseIds)
            ->with('specialties.level')
            ->get()
            ->mapWithKeys(fn($course) => [$course->id => $course->specialties]);

        $timetable['timetable'] = $days->map(fn($day) => [
            ...$day,
            'slots' => collect($day['slots'])->map(function (array $slot) use ($shared, $specialtyId) {
                $specialties = $shared->get($slot['course_id']) ?? collect();

                return [
                    ...$slot,
                    'is_joint' => $specialties->count() > 1,
                    'shared_specialties' => $specialties
                        ->reject(fn($specialty) => $specialty->id === $specialtyId)
                        ->map(fn($specialty) => [
                            'id' => $specialty->id,
                            'specialty_name' => $specialty->specialty_name,
                            'level_name' => $specialty->level?->name,
                            'level_number' => $specialty->level?->level,
                        ])
                        ->values()
                        ->all(),
                ];
            })->values()->all(),
        ])->values()->all();

        return $timetable;
    }
}
