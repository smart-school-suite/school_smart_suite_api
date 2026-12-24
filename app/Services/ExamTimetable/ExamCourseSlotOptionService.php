<?php

namespace App\Services\ExamTimetable;

use App\Constant\Constraint\ExamTimetable\Assignment\RequestedAssignment;
use App\Constant\Constraint\ExamTimetable\Course\CourseTimeRequest;
use App\Constant\Violation\ExamTimetable\Assignment\RequestedAssignment as RequestedAssignmentViolation;
use App\Constant\Violation\ExamTimetable\Course\CourseRequestedSlot;
use App\Constant\Violation\ExamTimetable\Course\RequiredJointCourse;
use App\Constant\Violation\ExamTimetable\Hall\HallUnavailable;
use App\Constant\Violation\ExamTimetable\Invigilator\InvigilatorUnavailable;
use App\Constant\Violation\ExamTimetable\Schedule\OperationalPeriod;
use App\Constant\Violation\ExamTimetable\Student\CandidateBusy;
use App\Constant\Violation\ExamTimetable\Student\StudentDailyLoad;
use App\Exceptions\AppException;
use App\Models\Exams;
use App\Schedular\ExamTimetable\Constraints\Contracts\ConstraintHandler;
use App\Schedular\ExamTimetable\Constraints\Registry\ConstraintRegistry;
use App\Schedular\ExamTimetable\Constraints\Validator\Course\CourseRequestedSlotValidator;
use App\Schedular\ExamTimetable\Constraints\Validator\Course\RequiredJointCourseSlotValidator;
use App\Schedular\ExamTimetable\Constraints\Validator\Assignment\RequestedAssignmentValidator;
use App\Schedular\ExamTimetable\Constraints\Validator\Schedule\OperationalPeriodValidator;
use App\Schedular\ExamTimetable\Constraints\Validator\Student\CandidateBusyValidator;
use App\Schedular\ExamTimetable\Constraints\Validator\Student\StudentDailyLoadValidator;
use App\Schedular\ExamTimetable\Context\ExamTimetableContext;
use App\Schedular\ExamTimetable\Context\RequestContext;
use App\Schedular\ExamTimetable\Core\State;
use App\Schedular\ExamTimetable\Exceptions\HardConstraintFailureException;
use App\Schedular\ExamTimetable\Grid\DayBuilder;
use App\Schedular\ExamTimetable\Placement\Resources\ResourceAllocator;
use App\Schedular\ExamTimetable\Placement\Support\Time;
use App\Services\ExamTimetable\Support\ExamSchedulerInput;

/**
 * The times a course's exam can be requested at, each checked the way
 * generation places a requested time: against the exam hours, the joint
 * courses, the other requested exams, the candidates' other exams and the
 * exams-per-day limit, and then given halls with enough seats and enough
 * free invigilators (none teaching the course). A time that passes is one
 * generation can place as requested.
 *
 * Each course is checked with the other courses' requests already placed,
 * so picking one time never hides a clash with another.
 */
class ExamCourseSlotOptionService
{
    // Start times are offered on the hour, plus right after each exam already on the date.
    private const STEP = 60;

    public function __construct(private ExamSchedulerInput $input) {}

    /**
     * @param array $params the constraint payload, plus course_ids and dates
     */
    public function options(object $currentSchool, string $examId, array $params): array
    {
        $exam = Exams::where('school_branch_id', $currentSchool->id)
            ->with(['schoolYear.specialty', 'examtype'])
            ->find($examId);

        if (!$exam) {
            throw new AppException('Exam not found', 404, 'Exam Not Found', 'The exam does not exist or was deleted.');
        }

        $payload = $this->input->build($currentSchool->id, $exam, $params);
        $courses = collect($payload['courses'])->keyBy('course_id');
        $dates = collect($params['dates'])->unique()->sort()->values()->all();

        $result = [];
        foreach (array_unique($params['course_ids']) as $courseId) {
            $course = $courses->get($courseId);
            $result[] = $course
                ? $this->course($payload, $course, $dates)
                : ['course_id' => $courseId, 'error' => 'not_on_exam', 'dates' => []];
        }

        return [
            'candidate_count' => $payload['candidate_count'],
            'hall_count' => count($payload['halls']),
            'invigilator_count' => count($payload['invigilators']),
            'courses' => $result,
        ];
    }

    private function course(array $payload, array $course, array $dates): array
    {
        $courseId = $course['course_id'];

        // The other courses' requests stay; this course's own are left out, it is what is being chosen.
        $without = fn(array $rows) => array_values(array_filter($rows, fn(array $row) => ($row['course_id'] ?? null) !== $courseId));
        $soft = $payload['soft_constraints'];
        foreach ([CourseTimeRequest::KEY, RequestedAssignment::KEY] as $key) {
            if (isset($soft[$key])) {
                $soft[$key] = $without($soft[$key]);
            }
        }

        ExamTimetableContext::setRequestPayload([...$payload, 'soft_constraints' => $soft]);
        $context = RequestContext::fromPayload();
        $state = new State();

        try {
            app(DayBuilder::class)->build($state);
            app(ConstraintRegistry::class)->enforce($state, ConstraintHandler::BEFORE_PLACEMENT);
        } catch (HardConstraintFailureException) {
            return ['course_id' => $courseId, 'error' => 'hard_constraints', 'dates' => []];
        }

        $length = $context->sessionDurationCourse($courseId);
        // Joint courses are courses of the specialty too, so their titles are here.
        $names = $context->courses()->pluck('course_title', 'course_id')->all();

        return [
            'course_id' => $courseId,
            'duration' => $length,
            'candidate_count' => $context->candidateCountFor($courseId),
            'dates' => array_map(fn(string $date) => $this->date($state, $context, $courseId, $date, $length, $names), $dates),
        ];
    }

    private function date(State $state, RequestContext $context, string $courseId, string $date, int $length, array $names): array
    {
        $window = $context->operationalHourDate($date);
        if (!$window || !isset($state->dateGrid[$date])) {
            return ['date' => $date, 'open' => false, 'busy' => [], 'options' => []];
        }

        $open = Time::toMinutes($window['start_time']);
        $close = Time::toMinutes($window['end_time']);
        $busy = $state->sessions($date, $courseId);

        $starts = [$open];
        for ($start = (int) ceil($open / self::STEP) * self::STEP; $start + $length <= $close; $start += self::STEP) {
            $starts[] = $start;
        }
        foreach ($busy as $session) {
            $starts[] = Time::toMinutes($session['end_time']);
        }
        $starts = array_values(array_unique(array_filter($starts, fn(int $start) => $start >= $open && $start + $length <= $close)));
        sort($starts);

        return [
            'date' => $date,
            'open' => true,
            'start_time' => $window['start_time'],
            'end_time' => $window['end_time'],
            'busy' => array_map(fn(array $session) => [
                'course_id' => $session['course_id'],
                'course_title' => $names[$session['course_id']] ?? null,
                'start_time' => $session['start_time'],
                'end_time' => $session['end_time'],
                'source' => $session['source'] ?? null,
            ], $busy),
            'options' => array_map(fn(int $start) => $this->option($state, $context, $courseId, $date, $start, $start + $length, $names), $starts),
        ];
    }

    /** One start time, checked as a requested time is when generation places it. */
    private function option(State $state, RequestContext $context, string $courseId, string $date, int $start, int $end, array $names): array
    {
        $params = [
            'course_id' => $courseId,
            'date' => $date,
            'start_time' => Time::toTime($start),
            'end_time' => Time::toTime($end),
            'slot_type' => CourseTimeRequest::KEY,
        ];

        $blockers = [
            ...app(OperationalPeriodValidator::class)->check($params, $state),
            ...app(RequiredJointCourseSlotValidator::class)->check($params, $state),
            ...app(RequestedAssignmentValidator::class)->check($params, $state),
            ...app(CourseRequestedSlotValidator::class)->check($params, $state),
            ...app(CandidateBusyValidator::class)->check($params, $state),
            ...app(StudentDailyLoadValidator::class)->check($params, $state),
        ];

        $halls = [];
        if (!$blockers) {
            $allocation = app(ResourceAllocator::class)->allocate($state, [
                ...$params,
                'preferred_hall_ids' => $context->requestsOverlapping($context->hallRequestedSlots(), $date, $start, $end)->pluck('hall_id')->all(),
                'preferred_invigilator_ids' => $context->requestsOverlapping($context->invigilatorRequestedSlots(), $date, $start, $end)->pluck('invigilator_id')->all(),
            ]);
            $allocation['ok'] ? $halls = $allocation['halls'] : $blockers = $allocation['blockers'];
        }

        return [
            'start_time' => $params['start_time'],
            'end_time' => $params['end_time'],
            'available' => !$blockers,
            'halls' => array_map(fn(array $hall) => [
                'hall_id' => $hall['hall_id'],
                'hall_name' => $hall['hall_name'],
                'capacity' => $hall['capacity'],
                'candidate_count' => $hall['candidate_count'],
                'shared' => (bool) ($hall['shared'] ?? false),
                'invigilators' => array_values(array_map(fn(string $id) => [
                    'invigilator_id' => $id,
                    'name' => $context->invigilator($id)['name'] ?? null,
                ], $hall['invigilators'] ?? [])),
            ], $halls),
            'reasons' => $this->reasons($blockers, $context, $names),
        ];
    }

    /** Short reasons a time can't be used, most telling first, without repeats. */
    private function reasons(array $blockers, RequestContext $context, array $names): array
    {
        $reasons = [];
        foreach ($blockers as $blocker) {
            $name = fn() => $names[$blocker['course_id'] ?? ''] ?? 'another exam';
            $window = fn() => isset($blocker['start_time'], $blocker['end_time']) ? " {$blocker['start_time']}–{$blocker['end_time']}" : '';

            [$key, $text] = match ($blocker['key']) {
                RequiredJointCourse::KEY => ['clash', "Clashes with the joint exam {$name()}{$window()}"],
                CourseRequestedSlot::KEY, RequestedAssignmentViolation::KEY => ['clash', "Clashes with {$name()}{$window()}"],
                CandidateBusy::KEY => ['candidates', 'Some candidates sit another exam then'],
                StudentDailyLoad::KEY => ['daily_load', "The date already has {$blocker['sessions']} exams, the most a day is {$blocker['max_sessions']}"],
                OperationalPeriod::KEY => ['hours', 'Outside the exam hours of the date'],
                HallUnavailable::KEY => ['halls', "Not enough free seats: {$blocker['seats_free']} of {$blocker['seats_needed']}"],
                InvigilatorUnavailable::KEY => ['invigilators', "Not enough free invigilators: {$blocker['invigilators_free']} of {$blocker['invigilators_needed']}"],
                default => ['other', 'Generation could not place the exam then'],
            };
            $reasons[$key . $text] = ['key' => $key, 'message' => $text];
        }

        return array_values($reasons);
    }
}
