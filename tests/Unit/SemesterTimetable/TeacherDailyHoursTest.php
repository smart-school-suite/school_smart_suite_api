<?php

namespace Tests\Unit\SemesterTimetable;

use App\Schedular\SemesterTimetable\Builders\DiagnosticBuilder\Core\DiagnosticRegistry;
use App\Schedular\SemesterTimetable\Constraints\Registry\ConstraintRegistry;
use App\Schedular\SemesterTimetable\Core\State;
use App\Schedular\SemesterTimetable\DTO\GridSlotDTO;
use App\Schedular\SemesterTimetable\Grid\GridBuilder;
use App\Schedular\SemesterTimetable\Placement\PlacementEngine;
use App\Schedular\SemesterTimetable\Solution\Catalog\ConstraintCatalog;
use App\Schedular\SemesterTimetable\Solution\Definitions\Teacher\TeacherDailyHoursDefinition;
use App\Schedular\SemesterTimetable\Solution\SolutionEngine;
use App\Schedular\SemesterTimetable\Solution\Support\RequestEdit;
use Tests\TestCase;

/**
 * Soft constraint teacher_daily_hours: the most teaching hours a teacher may
 * have in a day, counting their busy periods that day in other timetables.
 */
class TeacherDailyHoursTest extends TestCase
{
    /** Monday and Tuesday, 08:00-12:00, 60-minute periods (4 a day). */
    private function payload(?array $daily, array $extra = [], array $soft = []): array
    {
        return array_replace([
            'teachers' => [['teacher_id' => 't1', 'name' => 'Abel'], ['teacher_id' => 't2', 'name' => 'Bih']],
            'halls' => [['hall_id' => 'h1']],
            'teacher_courses' => [['teacher_id' => 't1', 'course_id' => 'c1']],
            'teacher_busy_periods' => [],
            'hard_constraints' => [
                'operational_period' => ['start_time' => '08:00', 'end_time' => '12:00', 'operational_days' => ['monday', 'tuesday']],
                'schedule_period_duration_minutes' => ['duration_minutes' => 60],
            ],
            'soft_constraints' => array_filter(['teacher_daily_hours' => $daily] + $soft),
        ], $extra);
    }

    private function generate(array $payload): State
    {
        $state = new State();
        (new GridBuilder())->buildGrid($state, $payload);
        (new PlacementEngine())->place($state, $payload);
        app(ConstraintRegistry::class)->enforceConstraints($payload, $state);

        return $state;
    }

    /** @return string[] "day HH:MM" of the teacher's lessons */
    private function lessonsOf(State $state, string $teacherId, ?string $day = null): array
    {
        return array_values(array_map(
            fn(GridSlotDTO $slot) => "{$slot->day} {$slot->start_time}",
            array_filter($state->grid, fn(GridSlotDTO $slot) => $slot->teacher_id === $teacherId
                && !empty($slot->course_id)
                && ($day === null || $slot->day === $day))
        ));
    }

    private function violations(State $state): array
    {
        return array_values(array_filter(
            $state->violations['soft'] ?? [],
            fn($violation) => ($violation['constraint_failed']['key'] ?? null) === 'teacher_daily_hours'
        ));
    }

    public function test_placement_stops_at_the_daily_maximum(): void
    {
        $state = $this->generate($this->payload(['max_hours' => 2]));

        $this->assertSame(['monday 08:00', 'monday 09:00', 'tuesday 08:00', 'tuesday 09:00'], $this->lessonsOf($state, 't1'));
        $this->assertEmpty($this->violations($state));
    }

    public function test_hours_taught_elsewhere_that_day_count(): void
    {
        $state = $this->generate($this->payload(['max_hours' => 3], [
            'teacher_busy_periods' => [
                ['teacher_id' => 't1', 'day' => 'monday', 'start_time' => '13:00', 'end_time' => '15:00'],
            ],
        ]));

        $this->assertSame(['monday 08:00'], $this->lessonsOf($state, 't1', 'monday'));
        $this->assertCount(3, $this->lessonsOf($state, 't1', 'tuesday'));
        $this->assertEmpty($this->violations($state));
    }

    public function test_a_teacher_exception_overrides_the_default(): void
    {
        $state = $this->generate($this->payload([
            'max_hours' => 1,
            'teacher_exceptions' => [['teacher_id' => 't1', 'max_hours' => 3]],
        ]));

        $this->assertCount(3, $this->lessonsOf($state, 't1', 'monday'));
    }

    public function test_other_teachers_take_the_periods_left_over(): void
    {
        $state = $this->generate($this->payload(['max_hours' => 2], [
            'teacher_courses' => [['teacher_id' => 't1', 'course_id' => 'c1'], ['teacher_id' => 't2', 'course_id' => 'c1']],
        ]));

        $this->assertCount(2, $this->lessonsOf($state, 't1', 'monday'));
        $this->assertCount(2, $this->lessonsOf($state, 't2', 'monday'));
    }

    public function test_placement_lessons_make_way_for_requested_ones(): void
    {
        $state = $this->generate($this->payload(['max_hours' => 2], soft: [
            'requested_assignments' => [
                ['course_id' => 'c1', 'teacher_id' => 't1', 'hall_id' => 'h1', 'day' => 'monday', 'start_time' => '11:00', 'end_time' => '12:00'],
            ],
        ]));

        $this->assertSame(['monday 08:00', 'monday 11:00'], $this->lessonsOf($state, 't1', 'monday'));
        $this->assertEmpty($this->violations($state));
    }

    public function test_a_day_over_because_of_teaching_elsewhere_is_reported(): void
    {
        $state = $this->generate($this->payload(['max_hours' => 2], [
            'teacher_busy_periods' => [
                ['teacher_id' => 't1', 'day' => 'tuesday', 'start_time' => '13:00', 'end_time' => '16:00'],
            ],
        ]));

        $this->assertSame([], $this->lessonsOf($state, 't1', 'tuesday'));
        $violations = $this->violations($state);
        $this->assertCount(1, $violations);
        $this->assertSame('tuesday', $violations[0]['constraint_failed']['day']);
        $this->assertEquals(3, $violations[0]['constraint_failed']['total_hours']);
        $this->assertSame('busy_elsewhere', $violations[0]['blockers'][0]['reason']);
    }

    public function test_requested_lessons_are_kept_and_a_day_still_over_is_reported(): void
    {
        $request = fn($start, $end) => ['course_id' => 'c1', 'teacher_id' => 't1', 'hall_id' => 'h1', 'day' => 'monday', 'start_time' => $start, 'end_time' => $end];
        $state = $this->generate($this->payload(['max_hours' => 1], soft: [
            'requested_assignments' => [$request('08:00', '09:00'), $request('10:00', '11:00')],
        ]));

        $this->assertSame(['monday 08:00', 'monday 10:00'], $this->lessonsOf($state, 't1', 'monday'));
        $violations = $this->violations($state);
        $this->assertCount(1, $violations);
        $this->assertSame('fixed_lessons', $violations[0]['blockers'][0]['reason']);
    }

    public function test_a_breach_becomes_a_diagnostic_and_a_teacher_exception_suggestion(): void
    {
        $payload = $this->payload(['max_hours' => 2], [
            'teacher_busy_periods' => [
                ['teacher_id' => 't1', 'day' => 'tuesday', 'start_time' => '13:00', 'end_time' => '16:00'],
            ],
        ]);
        $state = $this->generate($payload);

        $diagnostics = app(DiagnosticRegistry::class)->build($state->violations['soft']);
        $this->assertCount(1, $diagnostics);
        $this->assertSame('teacher_daily_hours', $diagnostics->first()->constraint_failed['type']);
        $this->assertNotEmpty($diagnostics->first()->blockers);

        $suggestions = app(SolutionEngine::class)->generate(['hard' => [], 'soft' => $diagnostics->all()], $payload, $state->grid, false);
        $this->assertArrayHasKey('tuesday', $suggestions);
        $this->assertStringContainsString('Allow up to 3 teaching hours a day for Abel', json_encode($suggestions));
    }

    public function test_applying_a_suggestion_writes_a_teacher_exception(): void
    {
        $request = ['teacher_max_daily_hours' => ['max_hours' => 2]];

        $edited = (new TeacherDailyHoursDefinition())->applyToRequest(
            $request,
            ['result' => ['teacher_id' => 't1', 'max' => 3]],
            new RequestEdit(app(ConstraintCatalog::class), [])
        );

        $this->assertSame(2, $edited['teacher_max_daily_hours']['max_hours']);
        $this->assertSame([['teacher_id' => 't1', 'max_hours' => 3]], $edited['teacher_max_daily_hours']['teacher_exceptions']);
    }
}
