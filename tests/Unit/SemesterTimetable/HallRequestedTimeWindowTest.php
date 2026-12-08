<?php

namespace Tests\Unit\SemesterTimetable;

use App\Schedular\SemesterTimetable\Constraints\Registry\ConstraintRegistry;
use App\Schedular\SemesterTimetable\Core\State;
use App\Schedular\SemesterTimetable\DTO\GridSlotDTO;
use App\Schedular\SemesterTimetable\Grid\GridBuilder;
use App\Schedular\SemesterTimetable\Placement\PlacementEngine;
use Tests\TestCase;

/**
 * Soft constraint hall_requested_time_windows: the lesson in the period is
 * taught in the requested hall; a busy hall reports the request instead.
 */
class HallRequestedTimeWindowTest extends TestCase
{
    private function generate(array $hallBusy = []): State
    {
        $payload = [
            'teachers' => [['teacher_id' => 't1']],
            'halls' => [['hall_id' => 'h1'], ['hall_id' => 'h2']],
            'teacher_courses' => [['teacher_id' => 't1', 'course_id' => 'c1']],
            'hall_busy_periods' => $hallBusy,
            'hard_constraints' => [
                'operational_period' => ['start_time' => '08:00', 'end_time' => '12:00', 'operational_days' => ['monday']],
                'schedule_period_duration_minutes' => ['duration_minutes' => 60],
            ],
            'soft_constraints' => [
                'hall_requested_time_windows' => [['hall_id' => 'h2', 'day' => 'monday', 'start_time' => '09:00', 'end_time' => '10:00']],
            ],
        ];

        $state = new State();
        (new GridBuilder())->buildGrid($state, $payload);
        (new PlacementEngine())->place($state, $payload);
        app(ConstraintRegistry::class)->enforceConstraints($payload, $state);

        return $state;
    }

    private function slotAt(State $state, string $start): GridSlotDTO
    {
        return collect($state->grid)->first(fn(GridSlotDTO $slot) => $slot->day === 'monday' && $slot->start_time === $start);
    }

    private function hallViolations(State $state): array
    {
        return array_values(array_filter(
            $state->violations['soft'] ?? [],
            fn($violation) => ($violation['constraint_failed']['key'] ?? null) === 'hall_requested_time_windows'
        ));
    }

    public function test_the_lesson_in_the_period_moves_to_the_requested_hall(): void
    {
        $state = $this->generate();

        $slot = $this->slotAt($state, '09:00');
        $this->assertSame(GridSlotDTO::TYPE_REGULAR, $slot->type);
        $this->assertSame('h2', $slot->hall_id);
        $this->assertSame('c1', $slot->course_id);
        $this->assertSame('t1', $slot->teacher_id);
        $this->assertSame([], $this->hallViolations($state));
    }

    public function test_a_busy_hall_reports_the_request(): void
    {
        $state = $this->generate([['hall_id' => 'h2', 'day' => 'monday', 'start_time' => '09:00', 'end_time' => '10:00']]);

        $this->assertCount(1, $this->hallViolations($state));
        $this->assertNotSame('h2', $this->slotAt($state, '09:00')->hall_id);
    }
}
