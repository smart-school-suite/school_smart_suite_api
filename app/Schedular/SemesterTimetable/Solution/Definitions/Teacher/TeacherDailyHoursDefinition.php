<?php

namespace App\Schedular\SemesterTimetable\Solution\Definitions\Teacher;

use App\Constant\Constraint\SemesterTimetable\Teacher\TeacherDailyHours as Constraint;
use App\Constant\Violation\SemesterTimetable\Teacher\TeacherDailyHours as Violation;
use App\Schedular\SemesterTimetable\Builders\BlockerBuilder\Blockers\Teacher\TeacherDailyHourBlocker;
use App\Schedular\SemesterTimetable\Builders\DiagnosticBuilder\Diagnostics\Teacher\TeacherDailyHour;
use App\Schedular\SemesterTimetable\Solution\Definitions\AbstractLimitDefinition;
use App\Schedular\SemesterTimetable\Solution\DTO\Issue;
use App\Schedular\SemesterTimetable\Solution\DTO\Remedy;
use App\Schedular\SemesterTimetable\Solution\DTO\Subject;
use App\Schedular\SemesterTimetable\Solution\Support\Cost;
use App\Schedular\SemesterTimetable\Solution\Support\SolutionContext;
use App\Schedular\SemesterTimetable\Solution\Support\Text;

/**
 * Most teaching hours a teacher may have in a day (soft). A day still over
 * after placement is over because of fixed lessons or teaching in other
 * timetables, so the remedy is "allow this teacher N hours a day", written
 * as a teacher exception of teacher_max_daily_hours.
 */
class TeacherDailyHoursDefinition extends AbstractLimitDefinition
{
    protected function name(): string
    {
        return 'Teacher daily hours';
    }

    protected function unit(): string
    {
        return 'teaching hours a day';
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
        return TeacherDailyHour::class;
    }

    public function blockerBuilder(): ?string
    {
        return TeacherDailyHourBlocker::class;
    }

    protected function requestLimit(): ?array
    {
        return ['teacher_max_daily_hours', 'max_hours', 'teacher_id'];
    }

    public function title(Subject $subject, ?SolutionContext $context = null): string
    {
        return 'Too many hours for ' . Text::teacher($subject, $context, 'a teacher') . ' on ' . Text::day($subject->day());
    }

    public function reason(Subject $obstacle, ?SolutionContext $context = null): string
    {
        $teacher = Text::teacher($obstacle, $context);
        $conflict = $obstacle->get('conflict', []);
        $total = $this->hours($conflict['total_hours'] ?? $obstacle->get('total_hours'));
        $busy = $this->hours($conflict['busy_hours'] ?? 0);
        $max = $this->hours($obstacle->get('max'));
        $elsewhere = $busy > 0 ? " ({$busy} of them in other timetables and joint courses)" : '';

        return "{$teacher} teaches {$total} hours on " . Text::day($obstacle->day()) . "{$elsewhere}, more than the maximum of {$max}";
    }

    public function adjustRequest(Issue $issue, SolutionContext $context): array
    {
        return $this->relax($issue->subject, $issue->subject->get('max'), $issue->subject->get('total_hours'), $context);
    }

    public function clearObstacle(Subject $obstacle, array $issues, SolutionContext $context): array
    {
        return $this->relax($obstacle, $obstacle->get('max'), $obstacle->get('conflict', [])['total_hours'] ?? null, $context);
    }

    /** One remedy: raise the teacher's daily maximum to the hours of their busiest day here. */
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
            label: "Allow up to {$newMax} teaching hours a day for {$teacher} (the maximum is {$this->hours($max)})",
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
