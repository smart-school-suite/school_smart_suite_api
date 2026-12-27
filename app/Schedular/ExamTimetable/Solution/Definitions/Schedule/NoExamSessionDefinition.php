<?php

namespace App\Schedular\ExamTimetable\Solution\Definitions\Schedule;

use App\Constant\Violation\ExamTimetable\Schedule\NoExamSession as Violation;
use App\Constant\Constraint\ExamTimetable\Course\CourseTimeRequest;
use App\Schedular\ExamTimetable\Placement\Support\Time;
use App\Schedular\ExamTimetable\Solution\Definitions\AbstractDefinition;
use App\Schedular\ExamTimetable\Solution\DTO\Remedy;
use App\Schedular\ExamTimetable\Solution\Support\Cost;
use App\Schedular\ExamTimetable\Solution\Support\RequestEdit;
use App\Schedular\ExamTimetable\Solution\DTO\Subject;
use App\Schedular\ExamTimetable\Solution\Support\SolutionContext;
use App\Schedular\ExamTimetable\Solution\Support\Text;

class NoExamSessionDefinition extends AbstractDefinition
{
    public function keys(): array
    {
        return [Violation::KEY];
    }

    protected function name(): string
    {
        return 'No exam at that time';
    }

    public function reason(Subject $obstacle, ?SolutionContext $context = null): string
    {
        return 'No exam takes place on ' . Text::when($obstacle);
    }

    /**
     * Hold an exam at the requested time, so the hall or invigilator asked
     * for then has an exam to serve: a course whose exam time is not fixed
     * by a request, and which could take place then.
     */
    public function clearObstacle(Subject $obstacle, array $issues, SolutionContext $context): array
    {
        $date = $obstacle->date();
        $start = $obstacle->get('start_time') ? Time::toMinutes($obstacle->get('start_time')) : null;
        if (!$date || $start === null) {
            return [];
        }

        $input = $context->input();
        $fixed = collect([...$input->courseRequestedSlots(), ...$input->requestedAssignments(), ...$input->jointCourses()])
            ->pluck('course_id')
            ->filter()
            ->all();

        return $input->courses()
            ->reject(fn(array $course) => in_array($course['course_id'], $fixed, true))
            ->map(function (array $course) use ($context, $input, $obstacle, $date, $start) {
                $end = $start + $input->sessionDurationCourse($course['course_id']);
                if (!$context->canHost($course['course_id'], $date, $start, $end)) {
                    return null;
                }
                $name = $context->courseName($course['course_id']) ?? 'a course';
                $time = Text::time(Time::toTime($start), Time::toTime($end));

                return new Remedy(
                    action: Remedy::MODIFY,
                    target: $obstacle,
                    label: "Hold the {$name} exam on " . Text::date($date) . " {$time}",
                    changes: [['field' => 'course_requested_slot', 'from' => null, 'to' => "{$name}, {$time}"]],
                    result: ['course_id' => $course['course_id'], 'date' => $date, 'start_time' => Time::toTime($start), 'end_time' => Time::toTime($end)],
                    cost: Cost::MOVE_OTHER_REQUEST,
                    occupies: ['date' => $date, 'start' => $start, 'end' => $end],
                );
            })
            ->filter()
            ->take(SolutionContext::MAX_ALTERNATIVES)
            ->values()
            ->all();
    }

    /** Adds the exam time as a course request. */
    public function applyToRequest(array $request, array $step, RequestEdit $edit): array
    {
        $result = $step['result'];
        $request[CourseTimeRequest::KEY] = [
            ...array_values($request[CourseTimeRequest::KEY] ?? []),
            ['course_id' => $result['course_id'], 'date' => $result['date'], 'start_time' => $result['start_time'], 'end_time' => $result['end_time']],
        ];

        return $request;
    }
}
