<?php

namespace App\Services\ResitTimetable\Support;

use App\Constant\Constraint\ExamTimetable\Assignment\RequestedAssignment;
use App\Constant\Constraint\ExamTimetable\Course\CourseTimeRequest;
use App\Constant\Constraint\ExamTimetable\Course\RequiredJointCourseSession;
use App\Constant\Constraint\ExamTimetable\Hall\HallRequestedSlot;
use App\Constant\Constraint\ExamTimetable\Invigilator\InvigilatorRequestedSlot;
use App\Constant\Constraint\ExamTimetable\Schedule\OperationalPeriod;
use App\Constant\Constraint\ExamTimetable\Schedule\SessionDuration;
use App\Constant\Constraint\ExamTimetable\Student\StudentDailyLoadRange;
use App\Models\Courses;
use App\Models\Hall;
use App\Models\ResitExam;
use App\Models\ResitTimetable\ResitInvigilator;
use App\Models\Teacher;
use App\Models\TeacherCoursePreference;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * The exam timetable scheduler's input for a resit exam, as generation builds
 * it: each course with its own candidates, the exam halls, the resit's
 * invigilators (with the courses they teach), what active exam and resit
 * timetables already use, the joint resit times and the constraints.
 *
 * Generation gathers the data itself, to report what is missing; checks that
 * only need the input (the requested time options) use build().
 */
class ResitSchedulerInput
{
    private const EXAM_HALL_TYPE = 'exam.hall';

    public function __construct(
        private ResitCandidates $candidates,
        private ResitActiveCommitments $commitments,
        private JointResitCourses $jointCourses,
    ) {}

    /**
     * @param array $constraints the constraint payload, as the generate request takes it
     */
    public function build(string $branchId, ResitExam $resitExam, array $constraints): array
    {
        $startDate = $resitExam->start_date ? Carbon::parse($resitExam->start_date)->format('Y-m-d') : null;
        $endDate = $resitExam->end_date ? Carbon::parse($resitExam->end_date)->format('Y-m-d') : null;

        $candidates = $this->candidates->byCourse($branchId, $resitExam);
        $courses = Courses::where('school_branch_id', $branchId)->whereIn('id', array_keys($candidates))->get()->values();
        $studentIds = collect($candidates)->flatten()->unique()->values()->all();
        $halls = Hall::where('school_branch_id', $branchId)
            ->where('status', 'available')
            ->whereHas('types', fn($query) => $query->where('key', self::EXAM_HALL_TYPE))
            ->get();
        $invigilators = ResitInvigilator::where('school_branch_id', $branchId)
            ->where('resit_exam_id', $resitExam->id)
            ->with('invigilatable')
            ->get()
            ->filter(fn(ResitInvigilator $invigilator) => $invigilator->invigilatable !== null)
            ->values();

        $busy = $startDate && $endDate
            ? $this->commitments->busyPeriodsForGeneration($branchId, $resitExam->id, $startDate, $endDate, $halls->pluck('id')->all(), $invigilators, $studentIds)
            : ['hall_busy_periods' => [], 'invigilator_busy_periods' => [], 'candidate_busy_periods' => []];

        return $this->body(
            $branchId,
            $resitExam,
            $constraints,
            $startDate,
            $endDate,
            $studentIds,
            $candidates,
            $courses,
            $halls,
            $invigilators,
            $busy,
            $this->jointCourses->periodsFor($branchId, $resitExam->id),
        );
    }

    /** The scheduler input from data already gathered. */
    public function body(
        string $branchId,
        ResitExam $resitExam,
        array $constraints,
        ?string $startDate,
        ?string $endDate,
        array $studentIds,
        array $candidates,
        Collection $courses,
        Collection $halls,
        Collection $invigilators,
        array $busy,
        array $jointCourses,
    ): array {
        $taught = $this->coursesTaught($branchId, $invigilators);

        return [
            'exam_id' => $resitExam->id,
            'resit_exam_id' => $resitExam->id,
            'specialty_id' => $resitExam->schoolYear?->specialty_id,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'candidate_count' => count($studentIds),
            'candidates_per_invigilator' => $constraints['candidates_per_invigilator'] ?? null,
            'courses' => $courses->map(fn($course) => [
                'course_id' => $course->id,
                'course_title' => $course->course_title,
                'course_code' => $course->course_code,
                'candidate_count' => count($candidates[$course->id] ?? []),
                'student_ids' => $candidates[$course->id] ?? [],
            ])->values()->all(),
            'halls' => $halls->map(fn(Hall $hall) => [
                'hall_id' => $hall->id,
                'hall_name' => $hall->name,
                'capacity' => (int) $hall->capacity,
            ])->values()->all(),
            'invigilators' => $invigilators->map(fn(ResitInvigilator $invigilator) => [
                'invigilator_id' => $invigilator->id,
                'name' => $invigilator->invigilatable->name ?? null,
                'courses_taught' => $taught[$invigilator->id] ?? [],
            ])->values()->all(),
            'hall_busy_periods' => $busy['hall_busy_periods'] ?? [],
            'invigilator_busy_periods' => $busy['invigilator_busy_periods'] ?? [],
            'candidate_busy_periods' => $busy['candidate_busy_periods'] ?? [],
            'hard_constraints' => array_filter([
                OperationalPeriod::KEY => $constraints[OperationalPeriod::KEY] ?? null,
                SessionDuration::KEY => $constraints[SessionDuration::KEY] ?? null,
                RequiredJointCourseSession::KEY => $jointCourses ?: null,
            ], fn($value) => !is_null($value)),
            'soft_constraints' => array_filter([
                RequestedAssignment::KEY => $constraints[RequestedAssignment::KEY] ?? null,
                CourseTimeRequest::KEY => $constraints[CourseTimeRequest::KEY] ?? null,
                HallRequestedSlot::KEY => $constraints[HallRequestedSlot::KEY] ?? null,
                InvigilatorRequestedSlot::KEY => $constraints[InvigilatorRequestedSlot::KEY] ?? null,
                StudentDailyLoadRange::KEY => $constraints[StudentDailyLoadRange::KEY] ?? null,
            ], fn($value) => !is_null($value)),
        ];
    }

    /** Courses each invigilator teaches; they never invigilate those resits. */
    private function coursesTaught(string $branchId, Collection $invigilators): array
    {
        $teacherIds = $invigilators
            ->filter(fn(ResitInvigilator $invigilator) => $invigilator->actorable_type === Teacher::class)
            ->pluck('actorable_id')
            ->all();

        $taught = TeacherCoursePreference::where('school_branch_id', $branchId)
            ->whereIn('teacher_id', $teacherIds)
            ->get(['teacher_id', 'course_id'])
            ->groupBy('teacher_id')
            ->map(fn(Collection $rows) => $rows->pluck('course_id')->unique()->values()->all());

        return $invigilators->mapWithKeys(fn(ResitInvigilator $invigilator) => [
            $invigilator->id => $invigilator->actorable_type === Teacher::class
                ? ($taught[$invigilator->actorable_id] ?? [])
                : [],
        ])->all();
    }
}
