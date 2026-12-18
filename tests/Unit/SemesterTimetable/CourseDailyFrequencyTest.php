<?php

namespace Tests\Unit\SemesterTimetable;

use App\Schedular\SemesterTimetable\Builders\DiagnosticBuilder\Core\DiagnosticRegistry;
use App\Schedular\SemesterTimetable\Constraints\Registry\ConstraintRegistry;
use App\Schedular\SemesterTimetable\Core\State;
use App\Schedular\SemesterTimetable\DTO\GridSlotDTO;
use App\Schedular\SemesterTimetable\Grid\GridBuilder;
use App\Schedular\SemesterTimetable\Placement\PlacementEngine;
use App\Schedular\SemesterTimetable\Solution\Catalog\ConstraintCatalog;
use App\Schedular\SemesterTimetable\Solution\Definitions\Course\CourseDailyFrequencyDefinition;
use App\Schedular\SemesterTimetable\Solution\SolutionEngine;
use App\Schedular\SemesterTimetable\Solution\Support\RequestEdit;
use Tests\TestCase;

/**
 * Soft constraint course_daily_frequency: the most periods a course may have
 * in a day, with per-course exceptions.
 */
class CourseDailyFrequencyTest extends TestCase
{
    /** Monday and Tuesday, 08:00-12:00, 60-minute periods (4 a day). */
    private function payload(?array $frequency, array $extra = [], array $soft = []): array
    {
        return array_replace([
            'teachers' => [['teacher_id' => 't1'], ['teacher_id' => 't2']],
            'halls' => [['hall_id' => 'h1']],
            'teacher_courses' => [
                ['teacher_id' => 't1', 'course_id' => 'c1', 'course_title' => 'Algorithms'],
            ],
            'hard_constraints' => [
                'operational_period' => ['start_time' => '08:00', 'end_time' => '12:00', 'operational_days' => ['monday', 'tuesday']],
                'schedule_period_duration_minutes' => ['duration_minutes' => 60],
            ],
            'soft_constraints' => array_filter(['course_daily_frequency' => $frequency] + $soft),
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

    /** @return string[] start times of the course's periods on the day */
    private function periodsOf(State $state, string $courseId, string $day): array
    {
        return array_values(array_map(
            fn(GridSlotDTO $slot) => $slot->start_time,
            array_filter($state->grid, fn(GridSlotDTO $slot) => $slot->course_id === $courseId && $slot->day === $day)
        ));
    }

    private function violations(State $state): array
    {
        return array_values(array_filter(
            $state->violations['soft'] ?? [],
            fn($violation) => ($violation['constraint_failed']['key'] ?? null) === 'course_daily_frequency'
        ));
    }

    public function test_without_the_constraint_one_course_fills_the_day(): void
    {
        $this->assertCount(4, $this->periodsOf($this->generate($this->payload(null)), 'c1', 'monday'));
    }

    public function test_placement_stops_at_the_daily_maximum(): void
    {
        $state = $this->generate($this->payload(['max_frequency' => 2]));

        $this->assertSame(['08:00', '09:00'], $this->periodsOf($state, 'c1', 'monday'));
        $this->assertSame(['08:00', '09:00'], $this->periodsOf($state, 'c1', 'tuesday'));
        $this->assertEmpty($this->violations($state));
    }

    public function test_other_courses_take_the_periods_left_over(): void
    {
        $state = $this->generate($this->payload(['max_frequency' => 2], [
            'teacher_courses' => [
                ['teacher_id' => 't1', 'course_id' => 'c1'],
                ['teacher_id' => 't2', 'course_id' => 'c2'],
            ],
        ]));

        $this->assertCount(2, $this->periodsOf($state, 'c1', 'monday'));
        $this->assertCount(2, $this->periodsOf($state, 'c2', 'monday'));
    }

    public function test_a_course_exception_overrides_the_default(): void
    {
        $state = $this->generate($this->payload([
            'max_frequency' => 1,
            'course_exceptions' => [['course_id' => 'c1', 'max_frequency' => 3]],
        ]));

        $this->assertCount(3, $this->periodsOf($state, 'c1', 'monday'));
    }

    public function test_joint_course_periods_count(): void
    {
        $state = $this->generate($this->payload(['max_frequency' => 2], [
            'hard_constraints' => [
                'operational_period' => ['start_time' => '08:00', 'end_time' => '12:00', 'operational_days' => ['monday']],
                'schedule_period_duration_minutes' => ['duration_minutes' => 60],
                'required_joint_course_periods' => [
                    ['course_id' => 'c1', 'teacher_id' => 't2', 'hall_id' => 'h1', 'day' => 'monday', 'start_time' => '11:00', 'end_time' => '12:00'],
                ],
            ],
        ]));

        $this->assertSame(['08:00', '11:00'], $this->periodsOf($state, 'c1', 'monday'));
        $this->assertEmpty($this->violations($state));
    }

    public function test_placement_periods_make_way_for_requested_ones(): void
    {
        $state = $this->generate($this->payload(['max_frequency' => 2], soft: [
            'requested_assignments' => [
                ['course_id' => 'c1', 'teacher_id' => 't1', 'hall_id' => 'h1', 'day' => 'monday', 'start_time' => '11:00', 'end_time' => '12:00'],
            ],
        ]));

        $this->assertSame(['08:00', '11:00'], $this->periodsOf($state, 'c1', 'monday'));
        $this->assertEmpty($this->violations($state));
    }

    public function test_requested_periods_are_kept_and_a_day_still_over_is_reported(): void
    {
        $request = fn($start, $end) => ['course_id' => 'c1', 'teacher_id' => 't1', 'hall_id' => 'h1', 'day' => 'monday', 'start_time' => $start, 'end_time' => $end];
        $state = $this->generate($this->payload(['max_frequency' => 1], soft: [
            'requested_assignments' => [$request('08:00', '09:00'), $request('10:00', '11:00')],
        ]));

        $this->assertSame(['08:00', '10:00'], $this->periodsOf($state, 'c1', 'monday'));
        $violations = $this->violations($state);
        $this->assertCount(1, $violations);
        $this->assertSame('c1', $violations[0]['constraint_failed']['course_id']);
        $this->assertSame(2, $violations[0]['constraint_failed']['course_frequency']);
    }

    public function test_a_breach_becomes_a_diagnostic_and_a_course_exception_suggestion(): void
    {
        $request = fn($start, $end) => ['course_id' => 'c1', 'teacher_id' => 't1', 'hall_id' => 'h1', 'day' => 'monday', 'start_time' => $start, 'end_time' => $end];
        $payload = $this->payload(['max_frequency' => 1], soft: [
            'requested_assignments' => [$request('08:00', '09:00'), $request('10:00', '11:00')],
        ]);
        $state = $this->generate($payload);

        $diagnostics = app(DiagnosticRegistry::class)->build($this->violations($state));
        $this->assertCount(1, $diagnostics);
        $this->assertNotEmpty($diagnostics->first()->blockers);

        $suggestions = app(SolutionEngine::class)->generate(['hard' => [], 'soft' => $diagnostics->all()], $payload, $state->grid, false);
        $this->assertArrayHasKey('monday', $suggestions);
        $this->assertStringContainsString('Allow up to 2 periods a day of', json_encode($suggestions));
    }

    public function test_applying_a_suggestion_writes_a_course_exception(): void
    {
        $request = ['course_max_daily_frequency' => ['max_frequency' => 1, 'course_exceptions' => [['course_id' => 'c2', 'max_frequency' => 3]]]];

        $edited = (new CourseDailyFrequencyDefinition())->applyToRequest(
            $request,
            ['result' => ['course_id' => 'c1', 'max' => 2]],
            new RequestEdit(app(ConstraintCatalog::class), [])
        );

        $this->assertSame(1, $edited['course_max_daily_frequency']['max_frequency']);
        $this->assertEqualsCanonicalizing(
            [['course_id' => 'c2', 'max_frequency' => 3], ['course_id' => 'c1', 'max_frequency' => 2]],
            $edited['course_max_daily_frequency']['course_exceptions']
        );
    }
}
