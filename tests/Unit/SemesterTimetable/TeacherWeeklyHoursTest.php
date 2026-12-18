<?php

namespace Tests\Unit\SemesterTimetable;

use App\Schedular\SemesterTimetable\Builders\DiagnosticBuilder\Core\DiagnosticRegistry;
use App\Schedular\SemesterTimetable\Constraints\Registry\ConstraintRegistry;
use App\Schedular\SemesterTimetable\Core\State;
use App\Schedular\SemesterTimetable\DTO\GridSlotDTO;
use App\Schedular\SemesterTimetable\Grid\GridBuilder;
use App\Schedular\SemesterTimetable\Placement\PlacementEngine;
use App\Schedular\SemesterTimetable\Solution\Catalog\ConstraintCatalog;
use App\Schedular\SemesterTimetable\Solution\Definitions\Teacher\TeacherWeeklyHoursDefinition;
use App\Schedular\SemesterTimetable\Solution\SolutionEngine;
use App\Schedular\SemesterTimetable\Solution\Support\RequestEdit;
use Tests\TestCase;

/**
 * Soft constraint teacher_weekly_hours: the most teaching hours a teacher may
 * have in the week, counting their busy periods in other timetables.
 */
class TeacherWeeklyHoursTest extends TestCase
{
    /** Monday and Tuesday, 08:00-12:00, 60-minute periods (8 a week). */
    private function payload(?array $weekly, array $extra = [], array $soft = []): array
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
            'soft_constraints' => array_filter(['teacher_weekly_hours' => $weekly] + $soft),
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
    private function lessonsOf(State $state, string $teacherId): array
    {
        return array_values(array_map(
            fn(GridSlotDTO $slot) => "{$slot->day} {$slot->start_time}",
            array_filter($state->grid, fn(GridSlotDTO $slot) => $slot->teacher_id === $teacherId && !empty($slot->course_id))
        ));
    }

    private function violations(State $state): array
    {
        return array_values(array_filter(
            $state->violations['soft'] ?? [],
            fn($violation) => ($violation['constraint_failed']['key'] ?? null) === 'teacher_weekly_hours'
        ));
    }

    public function test_without_the_constraint_every_period_is_taught(): void
    {
        $this->assertCount(8, $this->lessonsOf($this->generate($this->payload(null)), 't1'));
    }

    public function test_placement_stops_at_the_weekly_maximum(): void
    {
        $state = $this->generate($this->payload(['max_hours' => 5]));

        $this->assertSame(['monday 08:00', 'monday 09:00', 'monday 10:00', 'monday 11:00', 'tuesday 08:00'], $this->lessonsOf($state, 't1'));
        $this->assertEmpty($this->violations($state));
    }

    public function test_hours_taught_in_other_timetables_count_toward_the_week(): void
    {
        $state = $this->generate($this->payload(['max_hours' => 5], [
            'teacher_busy_periods' => [
                ['teacher_id' => 't1', 'day' => 'wednesday', 'start_time' => '08:00', 'end_time' => '11:00'],
            ],
        ]));

        $this->assertSame(['monday 08:00', 'monday 09:00'], $this->lessonsOf($state, 't1'));
        $this->assertEmpty($this->violations($state));
    }

    public function test_a_teacher_exception_overrides_the_default(): void
    {
        $state = $this->generate($this->payload([
            'max_hours' => 2,
            'teacher_exceptions' => [['teacher_id' => 't1', 'max_hours' => 6]],
        ]));

        $this->assertCount(6, $this->lessonsOf($state, 't1'));
    }

    public function test_other_teachers_take_the_periods_left_over(): void
    {
        $state = $this->generate($this->payload(['max_hours' => 3], [
            'teacher_courses' => [['teacher_id' => 't1', 'course_id' => 'c1'], ['teacher_id' => 't2', 'course_id' => 'c1']],
        ]));

        $this->assertCount(3, $this->lessonsOf($state, 't1'));
        $this->assertCount(3, $this->lessonsOf($state, 't2'));
    }

    public function test_placement_lessons_make_way_for_requested_ones(): void
    {
        $state = $this->generate($this->payload(['max_hours' => 3], soft: [
            'requested_assignments' => [
                ['course_id' => 'c1', 'teacher_id' => 't1', 'hall_id' => 'h1', 'day' => 'tuesday', 'start_time' => '11:00', 'end_time' => '12:00'],
            ],
        ]));

        // Placement filled Monday 08:00-11:00; the latest of those is freed for the request.
        $this->assertSame(['monday 08:00', 'monday 09:00', 'tuesday 11:00'], $this->lessonsOf($state, 't1'));
        $this->assertEmpty($this->violations($state));
    }

    public function test_a_week_over_because_of_teaching_elsewhere_is_reported(): void
    {
        $state = $this->generate($this->payload(['max_hours' => 2], [
            'teacher_busy_periods' => [
                ['teacher_id' => 't1', 'day' => 'wednesday', 'start_time' => '08:00', 'end_time' => '11:00'],
            ],
        ]));

        $this->assertSame([], $this->lessonsOf($state, 't1'));
        $violations = $this->violations($state);
        $this->assertCount(1, $violations);
        $this->assertSame('t1', $violations[0]['constraint_failed']['teacher_id']);
        $this->assertEquals(3, $violations[0]['constraint_failed']['total_hours']);
        $this->assertSame('busy_elsewhere', $violations[0]['blockers'][0]['reason']);
        $this->assertEquals(3, $violations[0]['blockers'][0]['busy_hours']);
    }

    public function test_requested_lessons_are_kept_and_a_week_still_over_is_reported(): void
    {
        $state = $this->generate($this->payload(['max_hours' => 1], soft: [
            'requested_assignments' => [
                ['course_id' => 'c1', 'teacher_id' => 't1', 'hall_id' => 'h1', 'day' => 'monday', 'start_time' => '08:00', 'end_time' => '09:00'],
                ['course_id' => 'c1', 'teacher_id' => 't1', 'hall_id' => 'h1', 'day' => 'tuesday', 'start_time' => '08:00', 'end_time' => '09:00'],
            ],
        ]));

        $this->assertSame(['monday 08:00', 'tuesday 08:00'], $this->lessonsOf($state, 't1'));
        $violations = $this->violations($state);
        $this->assertCount(1, $violations);
        $this->assertSame('tuesday', $violations[0]['constraint_failed']['day']);
        $this->assertSame('fixed_lessons', $violations[0]['blockers'][0]['reason']);
    }

    public function test_a_breach_becomes_a_diagnostic_and_a_teacher_exception_suggestion(): void
    {
        $payload = $this->payload(['max_hours' => 2], [
            'teacher_busy_periods' => [
                ['teacher_id' => 't1', 'day' => 'wednesday', 'start_time' => '08:00', 'end_time' => '11:00'],
            ],
        ]);
        $state = $this->generate($payload);

        $diagnostics = app(DiagnosticRegistry::class)->build($state->violations['soft']);
        $this->assertCount(1, $diagnostics);
        $this->assertSame('teacher_weekly_hours', $diagnostics->first()->constraint_failed['type']);

        $suggestions = app(SolutionEngine::class)->generate(['hard' => [], 'soft' => $diagnostics->all()], $payload, $state->grid, false);
        $this->assertStringContainsString('Allow up to 3 teaching hours a week for Abel', json_encode($suggestions));
    }

    public function test_applying_a_suggestion_writes_a_teacher_exception(): void
    {
        $request = ['teacher_max_weekly_hours' => ['max_hours' => 2, 'teacher_exceptions' => [['teacher_id' => 't2', 'max_hours' => 4]]]];

        $edited = (new TeacherWeeklyHoursDefinition())->applyToRequest(
            $request,
            ['result' => ['teacher_id' => 't1', 'max' => 3]],
            new RequestEdit(app(ConstraintCatalog::class), [])
        );

        $this->assertSame(2, $edited['teacher_max_weekly_hours']['max_hours']);
        $this->assertEqualsCanonicalizing(
            [['teacher_id' => 't2', 'max_hours' => 4], ['teacher_id' => 't1', 'max_hours' => 3]],
            $edited['teacher_max_weekly_hours']['teacher_exceptions']
        );
    }
}
