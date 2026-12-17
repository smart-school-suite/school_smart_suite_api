<?php

namespace Tests\Unit\SemesterTimetable;

use App\Constant\Constraint\SemesterTimetable\Schedule\BreakPeriod;
use App\Http\Requests\SemesterTimetable\GenerateSemesterTimetableRequest;
use App\Schedular\SemesterTimetable\Constraints\Registry\ConstraintRegistry;
use App\Schedular\SemesterTimetable\Core\State;
use App\Schedular\SemesterTimetable\DTO\GridSlotDTO;
use App\Schedular\SemesterTimetable\Grid\GridBuilder;
use App\Schedular\SemesterTimetable\Placement\PlacementEngine;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * Break periods are optional: some schools have none. Without one, the day
 * is filled with periods back to back and the generation still succeeds.
 */
class OptionalBreakTest extends TestCase
{
    private function payload(array $hard = []): array
    {
        return [
            'teachers' => [['teacher_id' => 't1']],
            'halls' => [['hall_id' => 'h1']],
            'teacher_courses' => [['teacher_id' => 't1', 'course_id' => 'c1']],
            'hard_constraints' => [
                'operational_period' => ['start_time' => '08:00', 'end_time' => '14:00', 'operational_days' => ['monday', 'tuesday']],
                'schedule_period_duration_minutes' => ['duration_minutes' => 60],
            ] + $hard,
            'soft_constraints' => [],
        ];
    }

    private function generate(array $payload): State
    {
        $state = new State();
        (new GridBuilder())->buildGrid($state, $payload);
        (new PlacementEngine())->place($state, $payload);
        app(ConstraintRegistry::class)->enforceConstraints($payload, $state);

        return $state;
    }

    /** @return string[] e.g. ["08:00-09:00", "B 12:00-12:30"] */
    private function monday(State $state): array
    {
        return array_values(array_map(
            fn(GridSlotDTO $slot) => ($slot->type === GridSlotDTO::TYPE_BREAK ? 'B ' : '') . "{$slot->start_time}-{$slot->end_time}",
            array_filter($state->grid, fn(GridSlotDTO $slot) => $slot->day === 'monday')
        ));
    }

    public function test_without_a_break_period_classes_run_back_to_back_all_day(): void
    {
        $state = $this->generate($this->payload());

        $this->assertSame(
            ['08:00-09:00', '09:00-10:00', '10:00-11:00', '11:00-12:00', '12:00-13:00', '13:00-14:00'],
            $this->monday($state)
        );
        $this->assertCount(6, array_filter($state->grid, fn($slot) => $slot->day === 'monday' && !empty($slot->course_id)));
        $this->assertEmpty($state->violations['hard'] ?? []);
    }

    public function test_an_empty_or_null_break_period_is_the_same_as_none(): void
    {
        $expected = $this->monday($this->generate($this->payload()));

        $this->assertSame($expected, $this->monday($this->generate($this->payload(['break_period' => null]))));
        $this->assertSame($expected, $this->monday($this->generate($this->payload([
            'break_period' => ['start_time' => null, 'end_time' => null, 'day_exceptions' => [], 'no_break_exceptions' => []],
        ]))));
    }

    public function test_with_a_break_period_the_day_keeps_it(): void
    {
        $day = $this->monday($this->generate($this->payload(['break_period' => ['start_time' => '11:00', 'end_time' => '11:30']])));

        $this->assertContains('B 11:00-11:30', $day);
    }

    public function test_the_generate_request_accepts_no_break_period(): void
    {
        $rules = array_filter(
            (new GenerateSemesterTimetableRequest())->rules(),
            fn($key) => str_starts_with($key, 'break_period') || str_starts_with($key, 'additional_breaks'),
            ARRAY_FILTER_USE_KEY
        );
        $valid = fn(array $data) => Validator::make($data, $rules)->passes();

        $this->assertTrue($valid([]));
        $this->assertTrue($valid(['break_period' => null]));
        $this->assertTrue($valid(['break_period' => ['start_time' => '12:00', 'end_time' => '12:30']]));
        $this->assertFalse($valid(['break_period' => ['start_time' => '12:00']]));
    }

    public function test_the_constraint_says_it_is_optional(): void
    {
        $this->assertStringStartsWith('Optional.', BreakPeriod::DESCRIPTION);
    }
}
