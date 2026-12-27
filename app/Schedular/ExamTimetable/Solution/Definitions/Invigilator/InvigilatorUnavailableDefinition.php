<?php

namespace App\Schedular\ExamTimetable\Solution\Definitions\Invigilator;

use App\Constant\Violation\ExamTimetable\Invigilator\InvigilatorUnavailable as Violation;
use App\Schedular\ExamTimetable\Solution\Definitions\AbstractDefinition;
use App\Schedular\ExamTimetable\Solution\Definitions\Concerns\ChangesExamSchedule;
use App\Schedular\ExamTimetable\Solution\DTO\Remedy;
use App\Schedular\ExamTimetable\Solution\DTO\Subject;
use App\Schedular\ExamTimetable\Solution\Support\Cost;
use App\Schedular\ExamTimetable\Solution\Support\RequestEdit;
use App\Schedular\ExamTimetable\Solution\Support\SolutionContext;
use App\Schedular\ExamTimetable\Solution\Support\Text;

/** Too few free invigilators who do not teach the course. */
class InvigilatorUnavailableDefinition extends AbstractDefinition
{
    use ChangesExamSchedule;

    public function keys(): array
    {
        return [Violation::KEY];
    }

    protected function name(): string
    {
        return 'Not enough invigilators';
    }

    public function reason(Subject $obstacle, ?SolutionContext $context = null): string
    {
        $teachers = count($obstacle->get('teaching_invigilator_ids', []));
        $when = $obstacle->date() ? ' on ' . Text::when($obstacle) : '';

        return 'Only ' . $obstacle->get('invigilators_free', 0) . ' of the ' . $obstacle->get('invigilators_needed') . " invigilators needed are free{$when}"
            . ($teachers ? " ({$teachers} more are free but teach the course)" : '');
    }

    public function clearObstacle(Subject $obstacle, array $issues, SolutionContext $context): array
    {
        $remedies = [];
        $ratio = (int) ($context->payload['candidates_per_invigilator'] ?? 0);
        $enough = $ratio > 0 ? $this->ratioThatFits($obstacle, $context, $ratio) : null;

        if ($enough) {
            $remedies[] = new Remedy(
                action: Remedy::RELAX,
                target: $obstacle,
                label: "Use one invigilator per {$enough} candidates (it is one per {$ratio} now)",
                changes: [['field' => 'candidates_per_invigilator', 'from' => $ratio, 'to' => $enough]],
                result: ['scope' => 'candidates_per_invigilator', 'candidates_per_invigilator' => $enough],
                cost: Cost::FEWER_INVIGILATORS + Cost::shift($enough - $ratio, 10),
            );
        }

        $duration = (int) (collect($issues)->map(fn($issue) => $issue->subject->get('duration'))->filter()->first() ?? 0);
        if ($duration) {
            array_push($remedies, ...$this->longerExamDays($obstacle, $context, $duration));
        }

        $missing = max(1, (int) $obstacle->get('invigilators_needed') - (int) $obstacle->get('invigilators_free'));
        $remedies[] = $this->review($obstacle, "Assign at least {$missing} more invigilator(s) to this exam who do not teach " . \App\Schedular\ExamTimetable\Solution\Support\Text::course($obstacle, $context));

        return $remedies;
    }

    /**
     * The smallest candidates-per-invigilator, in steps of 5, with which the
     * free invigilators are enough for the exam's halls (each hall needs at
     * least one). Null when even one per hall is too many.
     */
    private function ratioThatFits(Subject $obstacle, SolutionContext $context, int $ratio): ?int
    {
        $free = (int) $obstacle->get('invigilators_free', 0);
        $courseId = $obstacle->get('course_id') ?? $obstacle->conflict('course_id');
        $candidates = $courseId ? $context->input()->candidateCountFor($courseId) : $context->input()->candidateCount();

        // Seat the candidates in the largest halls first, as the allocator does.
        $seated = [];
        $left = $candidates;
        foreach ($context->input()->halls()->sortByDesc('capacity') as $hall) {
            if ($left <= 0) {
                break;
            }
            $seated[] = min($left, (int) $hall['capacity']);
            $left -= (int) $hall['capacity'];
        }
        if (!$seated || $free < count($seated)) {
            return null;
        }

        $largest = max($seated);
        for ($next = (intdiv($ratio, 5) + 1) * 5; $next < $largest + 5; $next += 5) {
            $needed = array_sum(array_map(fn(int $count) => max(1, (int) ceil($count / $next)), $seated));
            if ($needed <= $free) {
                return $next;
            }
        }

        return null;
    }

    public function applyToRequest(array $request, array $step, RequestEdit $edit): array
    {
        return $this->applySchedule($request, $step);
    }
}
