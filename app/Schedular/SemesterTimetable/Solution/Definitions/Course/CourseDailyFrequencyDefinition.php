<?php

namespace App\Schedular\SemesterTimetable\Solution\Definitions\Course;

use App\Constant\Constraint\SemesterTimetable\Course\CourseDailyFrequency as Constraint;
use App\Constant\Violation\SemesterTimetable\Course\CourseDailyFrequency as Violation;
use App\Schedular\SemesterTimetable\Builders\BlockerBuilder\Blockers\Course\CourseDailyFrequencyBlocker;
use App\Schedular\SemesterTimetable\Builders\DiagnosticBuilder\Diagnostics\Course\CourseDailyFrequencyDiagnostic;
use App\Schedular\SemesterTimetable\Solution\Definitions\AbstractLimitDefinition;
use App\Schedular\SemesterTimetable\Solution\DTO\Issue;
use App\Schedular\SemesterTimetable\Solution\DTO\Remedy;
use App\Schedular\SemesterTimetable\Solution\DTO\Subject;
use App\Schedular\SemesterTimetable\Solution\Exceptions\CannotApplyRemedy;
use App\Schedular\SemesterTimetable\Solution\Support\Cost;
use App\Schedular\SemesterTimetable\Solution\Support\RequestEdit;
use App\Schedular\SemesterTimetable\Solution\Support\SolutionContext;
use App\Schedular\SemesterTimetable\Solution\Support\Text;

/**
 * Most periods of a course a day (soft). A day still over after placement is
 * over because of requested lessons and joint courses, so the remedy is
 * "allow this course N periods a day", written as a course exception of
 * course_max_daily_frequency.
 */
class CourseDailyFrequencyDefinition extends AbstractLimitDefinition
{
    protected function name(): string
    {
        return 'Course daily frequency';
    }

    protected function unit(): string
    {
        return 'periods of this course a day';
    }

    public function constraintKey(): ?string
    {
        return Constraint::KEY;
    }

    public function violationKey(): ?string
    {
        return Violation::KEY;
    }

    public function diagnosticBuilder(): ?string
    {
        return CourseDailyFrequencyDiagnostic::class;
    }

    public function blockerBuilder(): ?string
    {
        return CourseDailyFrequencyBlocker::class;
    }

    public function title(Subject $subject, ?SolutionContext $context = null): string
    {
        return 'Too many periods of ' . Text::course($subject, $context, 'a course') . ' on ' . Text::day($subject->day());
    }

    public function reason(Subject $obstacle, ?SolutionContext $context = null): string
    {
        $count = $obstacle->get('conflict', [])['course_frequency'] ?? $obstacle->get('course_frequency');

        return Text::course($obstacle, $context) . " has {$count} requested or joint periods on " . Text::day($obstacle->day())
            . ', more than the maximum of ' . $obstacle->get('max');
    }

    public function adjustRequest(Issue $issue, SolutionContext $context): array
    {
        return $this->relax($issue->subject, $issue->subject->get('max'), $issue->subject->get('course_frequency'), $context);
    }

    public function clearObstacle(Subject $obstacle, array $issues, SolutionContext $context): array
    {
        return $this->relax($obstacle, $obstacle->get('max'), $obstacle->get('conflict', [])['course_frequency'] ?? null, $context);
    }

    /** One remedy: raise the course's maximum to the periods it was given. */
    private function relax(Subject $target, mixed $max, mixed $count, SolutionContext $context): array
    {
        $courseId = $target->get('course_id');

        if (!$courseId || !is_numeric($max) || !is_numeric($count)) {
            return [];
        }

        $course = Text::course($target, $context, 'this course');

        return [new Remedy(
            action: Remedy::RELAX,
            target: $target,
            label: "Allow up to {$count} periods a day of {$course} (the maximum is {$max})",
            changes: [['field' => 'max', 'from' => (int) $max, 'to' => (int) $count]],
            result: ['course_id' => $courseId, 'max' => (int) $count],
            cost: Cost::RELAX_LIMIT,
        )];
    }

    /** Writes the course exception, replacing any the course already has. */
    public function applyToRequest(array $request, array $step, RequestEdit $edit): array
    {
        $courseId = $step['result']['course_id'] ?? null;

        if (!$courseId) {
            throw new CannotApplyRemedy('This limit applies to every course, so it has to be raised by hand.');
        }

        $request['course_max_daily_frequency']['course_exceptions'] = collect($request['course_max_daily_frequency']['course_exceptions'] ?? [])
            ->reject(fn($exception) => ($exception['course_id'] ?? null) === $courseId)
            ->values()
            ->push(['course_id' => $courseId, 'max_frequency' => (int) $step['result']['max']])
            ->all();

        return $request;
    }
}
