<?php

namespace App\Schedular\SemesterTimetable\Solution\Definitions\Schedule;

use App\Constant\Constraint\SemesterTimetable\Schedule\ScheduleDailyPeriod as Constraint;
use App\Constant\Violation\SemesterTimetable\Schedule\ScheduleDailyPeriod as Violation;
use App\Schedular\SemesterTimetable\Builders\BlockerBuilder\Blockers\Schedule\ScheduleDailyPeriodBlocker;
use App\Schedular\SemesterTimetable\Builders\DiagnosticBuilder\Diagnostics\Schedule\DailyPeriodDiagnostic;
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
 * Fewest and most classes per day (soft). A day over its maximum because of
 * fixed lessons gets "allow N classes on that day"; a day under its minimum
 * gets "allow as few as N classes on that day". Both are written as a day
 * exception with min and max, which the request rules require together.
 */
class ScheduleDailyPeriodDefinition extends AbstractLimitDefinition
{
    protected function name(): string
    {
        return 'Classes per day';
    }

    protected function unit(): string
    {
        return 'classes';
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
        return DailyPeriodDiagnostic::class;
    }

    public function blockerBuilder(): ?string
    {
        return ScheduleDailyPeriodBlocker::class;
    }

    protected function requestLimit(): ?array
    {
        return ['schedule_periods_per_day', 'max_periods', 'day'];
    }

    public function title(Subject $subject, ?SolutionContext $context = null): string
    {
        return ($subject->get('breach') === 'under' ? 'Too few classes on ' : 'Too many classes on ') . Text::day($subject->day());
    }

    public function reason(Subject $obstacle, ?SolutionContext $context = null): string
    {
        $day = Text::day($obstacle->day());
        $total = $obstacle->get('total_period');

        if ($obstacle->get('breach') === 'under') {
            return match ($obstacle->get('reason')) {
                'not_enough_periods' => "{$day} only has {$obstacle->get('available_periods')} periods, fewer than the minimum of {$obstacle->get('min')} classes",
                default => "{$day} has {$total} classes, fewer than the minimum of {$obstacle->get('min')}: no teacher or hall was free for more",
            };
        }

        return "{$day} has {$total} fixed classes (joint courses and requested lessons), more than the maximum of {$obstacle->get('max')}";
    }

    public function adjustRequest(Issue $issue, SolutionContext $context): array
    {
        return $this->relax($issue->subject, $issue->day());
    }

    public function clearObstacle(Subject $obstacle, array $issues, SolutionContext $context): array
    {
        return $this->relax($obstacle, $obstacle->day() ?? ($issues[0] ?? null)?->day());
    }

    /** One remedy: move the limit of that day to what the day can actually hold. */
    private function relax(Subject $target, ?string $day): array
    {
        $total = $target->get('total_period') ?? $target->get('total_periods');

        if (!$day || !is_numeric($total)) {
            return [];
        }

        $total = (int) $total;

        if ($target->get('breach') === 'under') {
            $min = (int) $target->get('min');
            return [new Remedy(
                action: Remedy::RELAX,
                target: $target,
                label: "Allow as few as {$total} classes on " . ucfirst($day) . " (the minimum is {$min})",
                changes: [['field' => 'min', 'from' => $min, 'to' => $total]],
                result: ['day' => $day, 'min' => $total, 'scope' => 'day_exception'],
                cost: Cost::RELAX_LIMIT,
            )];
        }

        $max = (int) $target->get('max');
        return [new Remedy(
            action: Remedy::RELAX,
            target: $target,
            label: "Allow up to {$total} classes on " . ucfirst($day) . " (the maximum is {$max})",
            changes: [['field' => 'max', 'from' => $max, 'to' => $total]],
            result: ['day' => $day, 'max' => $total, 'scope' => 'day_exception'],
            cost: Cost::RELAX_LIMIT,
        )];
    }

    /** Writes the day exception with both limits, keeping the other one as it is for that day. */
    public function applyToRequest(array $request, array $step, RequestEdit $edit): array
    {
        $result = $step['result'];
        $day = $result['day'] ?? null;

        if (!$day) {
            throw new CannotApplyRemedy('This limit applies to the whole week, so it has to be changed by hand.');
        }

        $config = $request['schedule_periods_per_day'] ?? [];
        $current = collect($config['day_exceptions'] ?? [])->first(fn($exception) => strtolower($exception['day'] ?? '') === strtolower($day));
        $min = (int) ($result['min'] ?? $current['min_periods'] ?? $config['min_periods'] ?? 0);
        $max = (int) ($result['max'] ?? $current['max_periods'] ?? $config['max_periods'] ?? $min);

        return RequestEdit::dayException($request, 'schedule_periods_per_day', strtolower($day), [
            'min_periods' => min($min, $max),
            'max_periods' => max($min, $max),
        ]);
    }
}
