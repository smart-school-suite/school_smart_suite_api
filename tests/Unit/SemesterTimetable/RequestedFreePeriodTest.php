<?php

namespace Tests\Unit\SemesterTimetable;

use App\Schedular\SemesterTimetable\Constraints\Registry\ConstraintRegistry;
use App\Schedular\SemesterTimetable\Core\State;
use App\Schedular\SemesterTimetable\DTO\GridSlotDTO;
use App\Schedular\SemesterTimetable\Grid\GridBuilder;
use App\Schedular\SemesterTimetable\Placement\PlacementEngine;
use Tests\TestCase;

/** Soft constraint requested_free_periods: a picked period ends up empty. */
class RequestedFreePeriodTest extends TestCase
{
    private function generate(array $freePeriods): State
    {
        $payload = [
            'teachers' => [['teacher_id' => 't1']],
            'halls' => [['hall_id' => 'h1']],
            'teacher_courses' => [['teacher_id' => 't1', 'course_id' => 'c1']],
            'hard_constraints' => [
                'operational_period' => ['start_time' => '08:00', 'end_time' => '12:00', 'operational_days' => ['monday']],
                'schedule_period_duration_minutes' => ['duration_minutes' => 60],
            ],
            'soft_constraints' => ['requested_free_periods' => $freePeriods],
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

    public function test_a_free_period_removes_the_lesson_placed_there(): void
    {
        $state = $this->generate([['day' => 'monday', 'start_time' => '09:00', 'end_time' => '10:00']]);

        $free = $this->slotAt($state, '09:00');
        $this->assertSame(GridSlotDTO::TYPE_FREE, $free->type);
        $this->assertNull($free->course_id);
        $this->assertNull($free->teacher_id);
        $this->assertNull($free->hall_id);
        $this->assertEmpty($state->violations['soft'] ?? []);
    }

    public function test_other_periods_keep_their_lessons(): void
    {
        $state = $this->generate([['day' => 'monday', 'start_time' => '09:00', 'end_time' => '10:00']]);

        foreach (['08:00', '10:00', '11:00'] as $start) {
            $slot = $this->slotAt($state, $start);
            $this->assertSame(GridSlotDTO::TYPE_REGULAR, $slot->type);
            $this->assertSame('c1', $slot->course_id);
        }
    }
}
