<?php

namespace App\Schedular\SemesterTimetable\Solution\Definitions\Teacher;

use App\Constant\Constraint\SemesterTimetable\Teacher\TeacherWeeklyHours as Constraint;
use App\Constant\Violation\SemesterTimetable\Teacher\TeacherWeeklyHours as Violation;
use App\Schedular\SemesterTimetable\Builders\BlockerBuilder\Blockers\Teacher\TeacherWeeklyHourBlocker;
use App\Schedular\SemesterTimetable\Builders\DiagnosticBuilder\Diagnostics\Teacher\TeacherWeeklyHour;
use App\Schedular\SemesterTimetable\Solution\Definitions\AbstractLimitDefinition;
use App\Schedular\SemesterTimetable\Solution\DTO\Issue;
use App\Schedular\SemesterTimetable\Solution\DTO\Remedy;
use App\Schedular\SemesterTimetable\Solution\DTO\Subject;
use App\Schedular\SemesterTimetable\Solution\Support\Cost;
use App\Schedular\SemesterTimetable\Solution\Support\SolutionContext;
use App\Schedular\SemesterTimetable\Solution\Support\Text;

/**
 * Most teaching hours a teacher may have in the week (soft). A week still
 * over after placement is over because of fixed lessons or teaching in other
 * timetables, so the remedy is "allow this teacher N hours a week", written
 * as a teacher exception of teacher_max_weekly_hours.
 */
class TeacherWeeklyHoursDefinition extends AbstractLimitDefinition
{
    protected function name(): string
    {
        return 'Teacher weekly hours';
    }

    protected function unit(): string
    {
        return 'teaching hours a week';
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
        return TeacherWeeklyHour::class;
    }

    public function blockerBuilder(): ?string
    {
        return TeacherWeeklyHourBlocker::class;
    }

    protected function requestLimit(): ?array
    {
        return ['teacher_max_weekly_hours', 'max_hours', 'teacher_id'];
    }

    public function title(Subject $subject, ?SolutionContext $context = null): string
    {
        return 'Too many weekly hours for ' . Text::teacher($subject, $context, 'a teacher');
    }

    public function reason(Subject $obstacle, ?SolutionContext $context = null): string
    {
        $teacher = Text::teacher($obstacle, $context);
        $conflict = $obstacle->get('conflict', []);
        $total = $this->hours($conflict['total_hours'] ?? $obstacle->get('total_hours'));
        $busy = $this->hours($conflict['busy_hours'] ?? 0);
        $max = $this->hours($obstacle->get('max'));
        $elsewhere = $busy > 0 ? " ({$busy} of them in other timetables and joint courses)" : '';

        return "{$teacher} teaches {$total} hours this week{$elsewhere}, more than the maximum of {$max}";
    }

    public function adjustRequest(Issue $issue, SolutionContext $context): array
    {
        return $this->relax($issue->subject, $issue->subject->get('max_hours'), $issue->subject->get('total_hours'), $context);
    }

    public function clearObstacle(Subject $obstacle, array $issues, SolutionContext $context): array
    {
        return $this->relax($obstacle, $obstacle->get('max'), $obstacle->get('conflict', [])['total_hours'] ?? null, $context);
    }

    /** One remedy: raise the teacher's weekly maximum to the hours they actually teach. */
    private function relax(Subject $target, mixed $max, mixed $total, SolutionContext $context): array
    {
        $teacherId = $target->get('teacher_id');

        if (!$teacherId || !is_numeric($max) || !is_numeric($total)) {
            return [];
        }

        $newMax = (int) ceil((float) $total);
        $teacher = Text::teacher($target, $context, 'this teacher');

        return [new Remedy(
            action: Remedy::RELAX,
            target: $target,
            label: "Allow up to {$newMax} teaching hours a week for {$teacher} (the maximum is {$this->hours($max)})",
            changes: [['field' => 'max', 'from' => (float) $max, 'to' => $newMax]],
            result: ['teacher_id' => $teacherId, 'max' => $newMax],
            cost: Cost::RELAX_LIMIT,
        )];
    }

    private function hours(mixed $value): string
    {
        $value = round((float) $value, 2);

        return $value == (int) $value ? (string) (int) $value : (string) $value;
    }
}
