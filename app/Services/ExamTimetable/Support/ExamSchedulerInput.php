<?php

namespace App\Services\ExamTimetable\Support;

use App\Constant\Constraint\ExamTimetable\Assignment\RequestedAssignment;
use App\Constant\Constraint\ExamTimetable\Course\CourseTimeRequest;
use App\Constant\Constraint\ExamTimetable\Course\RequiredJointCourseSession;
use App\Constant\Constraint\ExamTimetable\Hall\HallRequestedSlot;
use App\Constant\Constraint\ExamTimetable\Invigilator\InvigilatorRequestedSlot;
use App\Constant\Constraint\ExamTimetable\Schedule\OperationalPeriod;
use App\Constant\Constraint\ExamTimetable\Schedule\SessionDuration;
use App\Constant\Constraint\ExamTimetable\Student\StudentDailyLoadRange;
use App\Models\AccessedStudent as ExamCandidate;
use App\Models\Course\CourseSpecialty;
use App\Models\ExamJointCourse\ExamJointCourseRef;
use App\Models\Exams;
use App\Models\ExamTimetable\ExamInvigilator;
use App\Models\Hall;
use App\Models\Teacher;
use App\Models\TeacherCoursePreference;
use App\Schedular\ExamTimetable\Placement\Support\Time;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * The scheduler input for an exam, built from the same data as generation
 * (GenerateExamTimetable): the specialty's active courses for the exam's
 * semester, the exam's candidates, the available exam halls, the exam's
 * invigilators, the halls and invigilators other active timetables use
 * during the exam period, and the joint courses' times.
 *
 * Unlike the job it reports nothing: missing data just gives an input the
 * scheduler can place nothing in, which callers explain themselves.
 */
class ExamSchedulerInput
{
    private const EXAM_HALL_TYPE = 'exam.hall';

    public function __construct(private ExamActiveCommitments $commitments) {}

    /**
     * @param array $constraints the constraint payload, as the generate request takes it
     */
    public function build(string $branchId, Exams $exam, array $constraints): array
    {
        $specialty = $exam->schoolYear?->specialty;
        $semesterId = $exam->examtype?->semester_id;
        $startDate = $exam->start_date ? Carbon::parse($exam->start_date)->format('Y-m-d') : null;
        $endDate = $exam->end_date ? Carbon::parse($exam->end_date)->format('Y-m-d') : null;

        $courses = $specialty ? $this->courses($branchId, $specialty->id, $semesterId) : collect();
        $halls = Hall::where('school_branch_id', $branchId)
            ->where('status', 'available')
            ->whereHas('types', fn($query) => $query->where('key', self::EXAM_HALL_TYPE))
            ->get();
        $invigilators = ExamInvigilator::where('school_branch_id', $branchId)
            ->where('exam_id', $exam->id)
            ->with('invigilatable')
            ->get()
            ->filter(fn(ExamInvigilator $invigilator) => $invigilator->invigilatable !== null)
            ->values();

        $busy = $startDate && $endDate
            ? $this->commitments->busyPeriodsForGeneration($branchId, $exam->id, $startDate, $endDate, $halls->pluck('id')->all(), $invigilators)
            : ['hall_busy_periods' => [], 'invigilator_busy_periods' => []];
        $taught = $this->coursesTaught($branchId, $invigilators);
        $joint = $this->jointCourses($branchId, $exam);

        return [
            'exam_id' => $exam->id,
            'specialty_id' => $specialty?->id,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'candidate_count' => ExamCandidate::where('school_branch_id', $branchId)->where('exam_id', $exam->id)->count(),
            'candidates_per_invigilator' => $constraints['candidates_per_invigilator'] ?? null,
            'courses' => $courses->map(fn($course) => [
                'course_id' => $course->id,
                'course_title' => $course->course_title,
                'course_code' => $course->course_code,
            ])->values()->all(),
            'halls' => $halls->map(fn(Hall $hall) => [
                'hall_id' => $hall->id,
                'hall_name' => $hall->name,
                'capacity' => (int) $hall->capacity,
            ])->values()->all(),
            'invigilators' => $invigilators->map(fn(ExamInvigilator $invigilator) => [
                'invigilator_id' => $invigilator->id,
                'name' => $invigilator->invigilatable->name ?? null,
                'courses_taught' => $taught[$invigilator->id] ?? [],
            ])->values()->all(),
            'hall_busy_periods' => $busy['hall_busy_periods'],
            'invigilator_busy_periods' => $busy['invigilator_busy_periods'],
            'hard_constraints' => array_filter([
                OperationalPeriod::KEY => $constraints[OperationalPeriod::KEY] ?? null,
                SessionDuration::KEY => $constraints[SessionDuration::KEY] ?? null,
                RequiredJointCourseSession::KEY => $joint ?: null,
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

    private function courses(string $branchId, string $specialtyId, ?string $semesterId): Collection
    {
        return CourseSpecialty::where('school_branch_id', $branchId)
            ->where('specialty_id', $specialtyId)
            ->whereHas('course', fn($query) => $query
                ->where('school_branch_id', $branchId)
                ->when($semesterId, fn($q) => $q->where('semester_id', $semesterId)))
            ->with('course')
            ->get()
            ->pluck('course')
            ->filter(fn($course) => $course && ($course->status ?? 'active') === 'active')
            ->unique('id')
            ->values();
    }

    /** Courses each invigilator teaches; they never invigilate those exams. */
    private function coursesTaught(string $branchId, Collection $invigilators): array
    {
        $teacherIds = $invigilators
            ->filter(fn(ExamInvigilator $invigilator) => $invigilator->actorable_type === Teacher::class)
            ->pluck('actorable_id')
            ->all();

        $taught = TeacherCoursePreference::where('school_branch_id', $branchId)
            ->whereIn('teacher_id', $teacherIds)
            ->get(['teacher_id', 'course_id'])
            ->groupBy('teacher_id')
            ->map(fn(Collection $rows) => $rows->pluck('course_id')->unique()->values()->all());

        return $invigilators->mapWithKeys(fn(ExamInvigilator $invigilator) => [
            $invigilator->id => $invigilator->actorable_type === Teacher::class ? ($taught[$invigilator->actorable_id] ?? []) : [],
        ])->all();
    }

    /** The joint courses' times; one without a time is left out (generation refuses to start then). */
    private function jointCourses(string $branchId, Exams $exam): array
    {
        $periods = [];
        $refs = ExamJointCourseRef::where('school_branch_id', $branchId)
            ->where('exam_id', $exam->id)
            ->with(['examJointCourse.examJointCourseSlot'])
            ->get();

        foreach ($refs as $ref) {
            foreach ($ref->examJointCourse?->examJointCourseSlot ?? [] as $slot) {
                $periods[] = [
                    'course_id' => $ref->examJointCourse->course_id,
                    'date' => Carbon::parse($slot->date)->format('Y-m-d'),
                    'start_time' => Time::normalize((string) $slot->getRawOriginal('start_time')),
                    'end_time' => Time::normalize((string) $slot->getRawOriginal('end_time')),
                ];
            }
        }

        return $periods;
    }
}
