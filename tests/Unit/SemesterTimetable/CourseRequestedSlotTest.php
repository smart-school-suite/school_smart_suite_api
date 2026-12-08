<?php

namespace Tests\Unit\SemesterTimetable;

use App\Schedular\SemesterTimetable\Constraints\Registry\ConstraintRegistry;
use App\Schedular\SemesterTimetable\Core\State;
use App\Schedular\SemesterTimetable\DTO\GridSlotDTO;
use App\Schedular\SemesterTimetable\Grid\GridBuilder;
use App\Schedular\SemesterTimetable\Placement\PlacementEngine;
use Tests\TestCase;

/**
 * Soft constraint course_requested_time_slots: the course takes the period
 * with one of its teachers who is free then and a free hall; when none of
 * its teachers, or none of the halls, is free the request is reported.
 */
class CourseRequestedSlotTest extends TestCase
{
    private function generate(array $teacherBusy = [], array $hallBusy = []): State
    {
        $payload = [
            'teachers' => [['teacher_id' => 't1'], ['teacher_id' => 't2'], ['teacher_id' => 't3']],
            'halls' => [['hall_id' => 'h1'], ['hall_id' => 'h2']],
            'teacher_courses' => [
                ['teacher_id' => 't1', 'course_id' => 'c1'],
                ['teacher_id' => 't2', 'course_id' => 'c1'],
                ['teacher_id' => 't3', 'course_id' => 'c2'],
            ],
            'teacher_busy_periods' => $teacherBusy,
            'hall_busy_periods' => $hallBusy,
            'hard_constraints' => [
                'operational_period' => ['start_time' => '08:00', 'end_time' => '12:00', 'operational_days' => ['monday']],
                'schedule_period_duration_minutes' => ['duration_minutes' => 60],
            ],
            'soft_constraints' => [
                'course_requested_time_slots' => [['course_id' => 'c1', 'day' => 'monday', 'start_time' => '09:00', 'end_time' => '10:00']],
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

    private function courseViolations(State $state): array
    {
        return array_values(array_filter(
            $state->violations['soft'] ?? [],
            fn($violation) => ($violation['constraint_failed']['key'] ?? null) === 'course_requested_time_slots'
        ));
    }

    private function busy(string $key, string $id): array
    {
        return [$key => $id, 'day' => 'monday', 'start_time' => '09:00', 'end_time' => '10:00'];
    }

    public function test_the_course_gets_a_free_teacher_and_a_free_hall(): void
    {
        // t1 teaches elsewhere then and h1 is in use; t2 and h2 are free.
        $state = $this->generate([$this->busy('teacher_id', 't1')], [$this->busy('hall_id', 'h1')]);

        $slot = $this->slotAt($state, '09:00');
        $this->assertSame('c1', $slot->course_id);
        $this->assertSame('t2', $slot->teacher_id);
        $this->assertSame('h2', $slot->hall_id);
        $this->assertSame([], $this->courseViolations($state));
    }

    public function test_a_hall_with_no_lessons_elsewhere_counts_as_free(): void
    {
        // Only h1 appears in the busy list; h2 has nothing booked at all.
        $state = $this->generate([], [$this->busy('hall_id', 'h1')]);

        $this->assertSame('h2', $this->slotAt($state, '09:00')->hall_id);
        $this->assertSame([], $this->courseViolations($state));
    }

    public function test_skipped_when_every_teacher_of_the_course_is_busy(): void
    {
        $state = $this->generate([$this->busy('teacher_id', 't1'), $this->busy('teacher_id', 't2')]);

        $this->assertCount(1, $this->courseViolations($state));
    }

    public function test_skipped_when_every_hall_is_busy(): void
    {
        $state = $this->generate([], [$this->busy('hall_id', 'h1'), $this->busy('hall_id', 'h2')]);

        $this->assertCount(1, $this->courseViolations($state));
    }
}
