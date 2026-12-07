<?php

namespace Tests\Unit\SemesterTimetable;

use App\Schedular\SemesterTimetable\Builders\DiagnosticBuilder\Core\DiagnosticRegistry;
use App\Schedular\SemesterTimetable\Constraints\Registry\ConstraintRegistry;
use App\Schedular\SemesterTimetable\Core\State;
use App\Schedular\SemesterTimetable\DTO\GridSlotDTO;
use App\Schedular\SemesterTimetable\Grid\GridBuilder;
use App\Schedular\SemesterTimetable\Placement\PlacementEngine;
use App\Schedular\SemesterTimetable\Solution\SolutionEngine;
use Tests\TestCase;

/**
 * Soft constraint schedule_periods_per_day: the fewest and most classes a
 * day may hold, with per-day exceptions.
 */
class DailyClassLimitTest extends TestCase
{
    /** Monday and Tuesday, 07:00-13:00, 60-minute periods (6 a day), one teacher and hall. */
    private function payload(?array $limits, array $soft = [], array $extra = []): array
    {
        return [
            'teachers' => [['teacher_id' => 't1']],
            'halls' => [['hall_id' => 'h1']],
            'teacher_courses' => [['teacher_id' => 't1', 'course_id' => 'c1']],
            'hard_constraints' => [
                'operational_period' => ['start_time' => '07:00', 'end_time' => '13:00', 'operational_days' => ['monday', 'tuesday']],
                'schedule_period_duration_minutes' => ['duration_minutes' => 60],
            ],
            'soft_constraints' => array_filter(['schedule_periods_per_day' => $limits] + $soft),
        ] + $extra;
    }

    private function generate(array $payload): State
    {
        $state = new State();
        (new GridBuilder())->buildGrid($state, $payload);
        (new PlacementEngine())->place($state, $payload);
        app(ConstraintRegistry::class)->enforceConstraints($payload, $state);

        return $state;
    }

    /** @return string[] start times of the classes of the day */
    private function classes(State $state, string $day): array
    {
        return array_values(array_map(
            fn(GridSlotDTO $slot) => $slot->start_time,
            array_filter($state->grid, fn(GridSlotDTO $slot) => $slot->day === $day && !empty($slot->course_id))
        ));
    }

    public function test_without_the_constraint_every_period_is_filled(): void
    {
        $state = $this->generate($this->payload(null));

        $this->assertCount(6, $this->classes($state, 'monday'));
        $this->assertEmpty($state->violations['soft'] ?? []);
    }

    public function test_the_latest_lessons_are_freed_down_to_the_maximum(): void
    {
        $state = $this->generate($this->payload(['min_periods' => 2, 'max_periods' => 4]));

        $this->assertSame(['07:00', '08:00', '09:00', '10:00'], $this->classes($state, 'monday'));
        $this->assertSame(['07:00', '08:00', '09:00', '10:00'], $this->classes($state, 'tuesday'));
        $freed = collect($state->grid)->first(fn($slot) => $slot->day === 'monday' && $slot->start_time === '12:00');
        $this->assertSame(GridSlotDTO::TYPE_FREE, $freed->type);
        $this->assertNull($freed->teacher_id);
        $this->assertNull($freed->hall_id);
        $this->assertEmpty($state->violations['soft'] ?? []);
    }

    public function test_a_day_exception_overrides_the_default(): void
    {
        $state = $this->generate($this->payload([
            'min_periods' => 1,
            'max_periods' => 5,
            'day_exceptions' => [['day' => 'tuesday', 'min_periods' => 1, 'max_periods' => 2]],
        ]));

        $this->assertCount(5, $this->classes($state, 'monday'));
        $this->assertSame(['07:00', '08:00'], $this->classes($state, 'tuesday'));
    }

    public function test_requested_lessons_are_kept_and_a_day_still_over_is_reported(): void
    {
        $state = $this->generate($this->payload(['min_periods' => 0, 'max_periods' => 1], [
            'requested_assignments' => [
                ['day' => 'monday', 'start_time' => '11:00', 'end_time' => '12:00', 'course_id' => 'c1', 'teacher_id' => 't1', 'hall_id' => 'h1'],
                ['day' => 'monday', 'start_time' => '12:00', 'end_time' => '13:00', 'course_id' => 'c1', 'teacher_id' => 't1', 'hall_id' => 'h1'],
            ],
        ]));

        // The requested 11:00 and 12:00 lessons stay; every other Monday lesson is freed.
        $this->assertSame(['11:00', '12:00'], $this->classes($state, 'monday'));
        $this->assertSame(['07:00'], $this->classes($state, 'tuesday'));

        $soft = $state->violations['soft'];
        $this->assertCount(1, $soft);
        $this->assertSame(['key' => 'schedule_periods_per_day', 'day' => 'monday', 'breach' => 'over', 'min' => 0, 'max' => 1, 'total_periods' => 2], $soft[0]['constraint_failed']);
        $this->assertSame('fixed_lessons', $soft[0]['blockers'][0]['reason']);
    }

    public function test_a_day_short_of_the_minimum_is_reported_with_the_reason(): void
    {
        // Only 6 periods a day, minimum 8.
        $state = $this->generate($this->payload(['min_periods' => 8, 'max_periods' => 8]));
        $this->assertSame('not_enough_periods', $state->violations['soft'][0]['blockers'][0]['reason']);
        $this->assertSame(6, $state->violations['soft'][0]['blockers'][0]['available_periods']);

        // The teacher is busy most of Monday: periods exist but stay empty.
        $state = $this->generate($this->payload(['min_periods' => 4, 'max_periods' => 6], [], [
            'teacher_busy_periods' => [['teacher_id' => 't1', 'day' => 'monday', 'start_time' => '08:00', 'end_time' => '13:00']],
        ]));
        $this->assertCount(1, $state->violations['soft']);
        $failed = $state->violations['soft'][0];
        $this->assertSame(['monday', 'under', 1], [$failed['constraint_failed']['day'], $failed['constraint_failed']['breach'], $failed['constraint_failed']['total_periods']]);
        $this->assertSame('no_free_teacher_or_hall', $failed['blockers'][0]['reason']);
    }

    public function test_breaches_become_diagnostics_and_day_exception_suggestions(): void
    {
        $payload = $this->payload(['min_periods' => 8, 'max_periods' => 10]);
        $state = $this->generate($payload);

        $diagnostics = app(DiagnosticRegistry::class)->build($state->violations['soft']);
        $this->assertCount(2, $diagnostics);

        $suggestions = app(SolutionEngine::class)->generate(['hard' => [], 'soft' => $diagnostics->all()], $payload, $state->grid, false);
        $this->assertArrayHasKey('monday', $suggestions);
        $this->assertStringContainsString('Allow as few as 6 classes on Monday', json_encode($suggestions['monday']));
    }

    public function test_applying_a_suggestion_writes_a_complete_day_exception(): void
    {
        $definition = new \App\Schedular\SemesterTimetable\Solution\Definitions\Schedule\ScheduleDailyPeriodDefinition();
        $request = $this->payload(['min_periods' => 8, 'max_periods' => 10])['soft_constraints'];

        $edited = $definition->applyToRequest($request, ['result' => ['day' => 'monday', 'min' => 6]], new \App\Schedular\SemesterTimetable\Solution\Support\RequestEdit(app(\App\Schedular\SemesterTimetable\Solution\Catalog\ConstraintCatalog::class), []));

        $this->assertSame(
            [['day' => 'monday', 'min_periods' => 6, 'max_periods' => 10]],
            array_map(fn($e) => array_intersect_key($e, array_flip(['day', 'min_periods', 'max_periods'])), $edited['schedule_periods_per_day']['day_exceptions'])
        );
    }

    public function test_the_minimum_may_not_exceed_the_maximum(): void
    {
        $rules = array_filter(
            (new \App\Http\Requests\SemesterTimetable\GenerateSemesterTimetableRequest())->rules(),
            fn($key) => str_starts_with($key, 'schedule_periods_per_day'),
            ARRAY_FILTER_USE_KEY
        );
        $valid = fn(array $limits) => \Illuminate\Support\Facades\Validator::make(['schedule_periods_per_day' => $limits], $rules)->passes();

        $this->assertTrue($valid(['min_periods' => 2, 'max_periods' => 5, 'day_exceptions' => [['day' => 'monday', 'min_periods' => 1, 'max_periods' => 3]]]));
        $this->assertFalse($valid(['min_periods' => 6, 'max_periods' => 5]));
        $this->assertFalse($valid(['min_periods' => 2, 'max_periods' => 5, 'day_exceptions' => [['day' => 'monday', 'min_periods' => 4, 'max_periods' => 3]]]));
    }
}
