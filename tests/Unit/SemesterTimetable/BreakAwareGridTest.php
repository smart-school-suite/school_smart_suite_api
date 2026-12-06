<?php

namespace Tests\Unit\SemesterTimetable;

use App\Schedular\SemesterTimetable\Core\State;
use App\Schedular\SemesterTimetable\DTO\GridSlotDTO;
use App\Schedular\SemesterTimetable\Exceptions\HardConstraintFailureException;
use App\Schedular\SemesterTimetable\Grid\BreakSchedule;
use App\Schedular\SemesterTimetable\Grid\DayPeriodGenerator;
use App\Schedular\SemesterTimetable\Grid\GridBuilder;
use App\Schedular\SemesterTimetable\Solution\Support\SolutionContext;
use Tests\TestCase;

/**
 * Periods are laid out around breaks: breaks stay at their clock times, full
 * periods fill the time around them and start as soon as a break ends, and
 * time too short for a full period is left free.
 */
class BreakAwareGridTest extends TestCase
{
    private function payload(string $open, string $close, int $duration, ?array $break, array $additional = [], array $extra = []): array
    {
        return ['hard_constraints' => array_filter([
            'operational_period' => ['start_time' => $open, 'end_time' => $close, 'operational_days' => ['monday']],
            'schedule_period_duration_minutes' => ['duration_minutes' => $duration],
            'break_period' => $break ? ['start_time' => $break[0], 'end_time' => $break[1]] + $extra : null,
            'additional_breaks' => $additional ?: null,
        ])];
    }

    /** @return string[] e.g. ["07:00-08:00", "B 12:00-12:15"] */
    private function day(array $payload): array
    {
        $state = new State();
        (new GridBuilder())->buildGrid($state, $payload);

        return array_map(
            fn(GridSlotDTO $slot) => ($slot->type === GridSlotDTO::TYPE_BREAK ? 'B ' : '') . "{$slot->start_time}-{$slot->end_time}",
            $state->grid
        );
    }

    public function test_a_break_between_periods_keeps_its_time_and_the_next_period_starts_after_it(): void
    {
        $this->assertSame(
            ['07:00-08:00', '08:00-09:00', '09:00-10:00', '10:00-11:00', '11:00-12:00', 'B 12:00-12:15', '12:15-13:15', '13:15-14:15'],
            $this->day($this->payload('07:00', '15:00', 60, ['12:00', '12:15']))
        );
    }

    public function test_a_break_inside_a_period_never_replaces_another_period(): void
    {
        $this->assertSame(
            ['07:00-08:00', '08:00-09:00', '09:00-10:00', '10:00-11:00', 'B 11:45-12:00', '12:00-13:00', '13:00-14:00', '14:00-15:00'],
            $this->day($this->payload('07:00', '15:00', 60, ['11:45', '12:00']))
        );
    }

    public function test_a_break_across_two_periods(): void
    {
        $this->assertSame(
            ['07:00-08:00', '08:00-09:00', '09:00-10:00', '10:00-11:00', 'B 11:45-12:15', '12:15-13:15', '13:15-14:15'],
            $this->day($this->payload('07:00', '15:00', 60, ['11:45', '12:15']))
        );
    }

    public function test_several_breaks_a_day(): void
    {
        $day = $this->day($this->payload('07:00', '16:00', 60, ['12:00', '13:00'], [
            ['name' => 'Morning break', 'start_time' => '09:30', 'end_time' => '09:45'],
            ['name' => 'Afternoon break', 'start_time' => '14:30', 'end_time' => '14:45'],
        ]));

        $this->assertSame(
            ['07:00-08:00', '08:00-09:00', 'B 09:30-09:45', '09:45-10:45', '10:45-11:45', 'B 12:00-13:00', '13:00-14:00', 'B 14:30-14:45', '14:45-15:45'],
            $day
        );
    }

    public function test_periods_that_do_not_divide_the_hour_fill_the_time_around_a_break(): void
    {
        // 45-minute periods: 10 fit around a 10:00-10:15 break (the old fixed grid made 8).
        $day = $this->day($this->payload('07:00', '15:00', 45, ['10:00', '10:15']));

        $this->assertCount(10, array_filter($day, fn($slot) => !str_starts_with($slot, 'B ')));
        $this->assertContains('B 10:00-10:15', $day);
        $this->assertContains('10:15-11:00', $day);
    }

    public function test_additional_breaks_can_be_limited_to_some_days_and_no_break_days_remove_all(): void
    {
        $schedule = BreakSchedule::fromHardConstraints([
            'break_period' => ['start_time' => '12:00', 'end_time' => '12:30', 'no_break_exceptions' => ['friday'],
                'day_exceptions' => [['day' => 'wednesday', 'start_time' => '11:00', 'end_time' => '11:30']]],
            'additional_breaks' => [['name' => 'Assembly', 'start_time' => '08:00', 'end_time' => '08:15', 'days' => ['monday']]],
        ]);

        $this->assertSame(['08:00', '12:00'], array_column($schedule->windowsFor('Monday'), 'start_time'));
        $this->assertSame(['12:00'], array_column($schedule->windowsFor('tuesday'), 'start_time'));
        $this->assertSame(['11:00'], array_column($schedule->windowsFor('wednesday'), 'start_time'));
        $this->assertSame([], $schedule->windowsFor('friday'));
    }

    public function test_breaks_are_clipped_to_the_day_and_merged_when_they_overlap_or_touch(): void
    {
        $layout = (new DayPeriodGenerator())->generate(420, 900, 60, [
            ['start' => 720, 'end' => 735, 'name' => 'Lunch'],
            ['start' => 735, 'end' => 750, 'name' => 'Prayer'],
            ['start' => 390, 'end' => 435, 'name' => 'Before school'],
        ]);

        $this->assertSame([[420, 435], [720, 750]], array_map(fn($b) => [$b['start'], $b['end']], $layout['breaks']));
        $this->assertSame('Lunch & Prayer', $layout['breaks'][1]['name']);
        $this->assertSame(435, $layout['periods'][0]['start']);
        // Time too short for a full period is left free, never squeezed into a shorter period.
        foreach ($layout['periods'] as $period) {
            $this->assertSame(60, $period['end'] - $period['start']);
        }
        $this->assertNotEmpty($layout['idle']);
    }

    public function test_breaks_leaving_no_room_for_a_period_are_reported(): void
    {
        $state = new State();

        try {
            (new GridBuilder())->buildGrid($state, $this->payload('07:00', '09:00', 60, ['07:30', '08:00'], [
                ['start_time' => '08:30', 'end_time' => '09:00'],
            ]));
            $this->fail('A day with no room for a period was accepted');
        } catch (HardConstraintFailureException) {
            $this->assertNotEmpty($state->violations['hard']);
        }
    }

    public function test_a_joint_course_must_match_the_generated_periods(): void
    {
        $builder = new GridBuilder();
        $payload = $this->payload('07:00', '15:00', 60, ['12:00', '12:15']);

        $payload['hard_constraints']['required_joint_course_periods'] = [
            ['day' => 'monday', 'course_id' => 'c1', 'start_time' => '12:15', 'end_time' => '13:15'],
        ];
        $state = new State();
        $builder->buildGrid($state, $payload);
        $this->assertSame('c1', collect($state->grid)->firstWhere('start_time', '12:15')->course_id);

        // 13:00-14:00 is not a period any more (periods restart at 12:15).
        $payload['hard_constraints']['required_joint_course_periods'][0] = ['day' => 'monday', 'course_id' => 'c1', 'start_time' => '13:00', 'end_time' => '14:00'];
        $this->expectException(HardConstraintFailureException::class);
        $builder->buildGrid(new State(), $payload);
    }

    public function test_the_solution_engine_sees_the_same_periods_and_every_break(): void
    {
        $payload = $this->payload('07:00', '15:00', 60, ['12:00', '12:15'], [['start_time' => '09:30', 'end_time' => '09:45']]);
        $context = new SolutionContext($payload, [], false);

        $this->assertSame([[570, 585], [720, 735]], $context->breakWindows('monday'));
        $this->assertTrue($context->isBlockedTime('monday', 540, 600));
        $this->assertSame([585, 645], $context->periods('monday')[2]);
    }
}
