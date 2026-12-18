<?php

namespace Tests\Unit\SemesterTimetable;

use App\Schedular\SemesterTimetable\Constraints\Registry\ConstraintRegistry;
use App\Schedular\SemesterTimetable\Core\State;
use App\Schedular\SemesterTimetable\DTO\GridSlotDTO;
use App\Schedular\SemesterTimetable\Grid\GridBuilder;
use App\Schedular\SemesterTimetable\Placement\PlacementEngine;
use Tests\TestCase;

/**
 * Soft constraint requested_assignments: the period gets exactly the
 * requested course, teacher and hall when the teacher and hall are free and
 * nothing else is requested then; otherwise the request is reported.
 */
class RequestedAssignmentTest extends TestCase
{
    private function generate(array $assignments, array $teacherBusy = [], array $hallBusy = []): State
    {
        $payload = [
            'teachers' => [['teacher_id' => 't1'], ['teacher_id' => 't2']],
            'halls' => [['hall_id' => 'h1'], ['hall_id' => 'h2']],
            'teacher_courses' => [
                ['teacher_id' => 't1', 'course_id' => 'c1'],
                ['teacher_id' => 't2', 'course_id' => 'c2'],
            ],
            'teacher_busy_periods' => $teacherBusy,
            'hall_busy_periods' => $hallBusy,
            'hard_constraints' => [
                'operational_period' => ['start_time' => '08:00', 'end_time' => '12:00', 'operational_days' => ['monday']],
                'schedule_period_duration_minutes' => ['duration_minutes' => 60],
            ],
            'soft_constraints' => ['requested_assignments' => $assignments],
        ];

        $state = new State();
        (new GridBuilder())->buildGrid($state, $payload);
        (new PlacementEngine())->place($state, $payload);
        app(ConstraintRegistry::class)->enforceConstraints($payload, $state);

        return $state;
    }

    private function assignment(string $course, string $teacher, string $hall, string $start = '09:00', string $end = '10:00'): array
    {
        return ['course_id' => $course, 'teacher_id' => $teacher, 'hall_id' => $hall, 'day' => 'monday', 'start_time' => $start, 'end_time' => $end];
    }

    private function slotAt(State $state, string $start): GridSlotDTO
    {
        return collect($state->grid)->first(fn(GridSlotDTO $slot) => $slot->day === 'monday' && $slot->start_time === $start);
    }

    private function violations(State $state): array
    {
        return array_values(array_filter(
            $state->violations['soft'] ?? [],
            fn($violation) => ($violation['constraint_failed']['key'] ?? null) === 'requested_assignments'
        ));
    }

    private function busy(string $key, string $id): array
    {
        return [$key => $id, 'day' => 'monday', 'start_time' => '09:00', 'end_time' => '10:00'];
    }

    public function test_the_period_gets_the_requested_course_teacher_and_hall(): void
    {
        $state = $this->generate([$this->assignment('c2', 't2', 'h2')]);

        $slot = $this->slotAt($state, '09:00');
        $this->assertSame(['c2', 't2', 'h2', GridSlotDTO::TYPE_REGULAR], [$slot->course_id, $slot->teacher_id, $slot->hall_id, $slot->type]);
        $this->assertSame([], $this->violations($state));
    }

    public function test_reported_when_the_teacher_is_busy(): void
    {
        $state = $this->generate([$this->assignment('c2', 't2', 'h2')], teacherBusy: [$this->busy('teacher_id', 't2')]);

        $this->assertCount(1, $this->violations($state));
        $this->assertNotSame('t2', $this->slotAt($state, '09:00')->teacher_id);
    }

    public function test_reported_when_the_hall_is_busy(): void
    {
        $state = $this->generate([$this->assignment('c2', 't2', 'h2')], hallBusy: [$this->busy('hall_id', 'h2')]);

        $this->assertCount(1, $this->violations($state));
    }

    public function test_two_assignments_in_the_same_period_compete_even_with_different_teachers_and_halls(): void
    {
        $state = $this->generate([$this->assignment('c1', 't1', 'h1'), $this->assignment('c2', 't2', 'h2')]);

        $this->assertCount(2, $this->violations($state));
    }

    public function test_assignments_in_different_periods_are_all_placed(): void
    {
        $state = $this->generate([$this->assignment('c1', 't1', 'h1', '08:00', '09:00'), $this->assignment('c2', 't2', 'h2', '10:00', '11:00')]);

        $this->assertSame('c1', $this->slotAt($state, '08:00')->course_id);
        $this->assertSame('c2', $this->slotAt($state, '10:00')->course_id);
        $this->assertSame([], $this->violations($state));
    }
}
