<?php

namespace Tests\Feature\SemesterTimetable;

use App\Services\SemesterTimetable\SlotRecommendationService;
use App\Services\SemesterTimetable\Support\ActiveCommitments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A recommended slot needs at least one hall of the semester's specialty
 * free at that time; only the specialty's usable halls are checked.
 */
class SlotRecommendationHallsTest extends TestCase
{
    use RefreshDatabase;

    /** Hall lessons elsewhere, as ActiveCommitments would return them. */
    private array $hallLessons = [];

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('period_durations')->insert(['id' => 'pd', 'name' => '1 hour', 'key' => '60', 'minutes' => 60, 'type_id' => 'pt']);
        DB::table('specialties')->insert(['id' => 'swe', 'specialty_name' => 'Software Engineering', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'b', 'department_id' => 'd', 'level_id' => 'l']);
        DB::table('school_academic_years')->insert(['id' => 'sy', 'start_date' => '2026-09-01', 'end_date' => '2027-07-01', 'specialty_id' => 'swe', 'system_academic_year_id' => 'say', 'school_branch_id' => 'b']);
        DB::table('school_semesters')->insert(['id' => 'ss', 'start_date' => '2026-09-01', 'end_date' => '2099-01-31', 'semester_id' => 'sem1', 'school_year_id' => 'sy', 'school_branch_id' => 'b']);
        DB::table('teachers')->insert(['id' => 't1', 'name' => 'Abel', 'first_name' => 'Abel', 'last_name' => 'N', 'password' => 'x', 'username' => 'abel', 'email' => 't1@example.test', 'gender_id' => 'g', 'school_branch_id' => 'b']);
        DB::table('hall_types')->insert(['id' => 'ht', 'name' => 'Lecture', 'key' => 'lecture.hall']);

        $commitments = new class($this) extends ActiveCommitments {
            public function __construct(private SlotRecommendationHallsTest $test) {}

            public function timetableLessons(string $schoolBranchId, ?string $exceptSemesterId = null, ?string $onlySemesterId = null, ?string $day = null, array $teacherIds = [], array $hallIds = [], array $exceptSemesterIds = []): Collection
            {
                return collect($this->test->lessons())
                    ->filter(fn(array $slot) => $hallIds && in_array($slot['hall_id'], $hallIds, true) && !$onlySemesterId)
                    ->map(fn(array $slot) => ActiveCommitments::normalize([...$slot, 'day' => $day, 'source' => 'Other timetable'], 'regular'))
                    ->values();
            }

            public function jointCourseSlots(string $schoolBranchId, ?string $sharedWithSemesterId = null, ?string $day = null, array $teacherIds = [], array $hallIds = [], bool $onlySharedWithSemester = false): Collection
            {
                return collect();
            }
        };
        $this->app->instance(ActiveCommitments::class, $commitments);
    }

    public function lessons(): array
    {
        return $this->hallLessons;
    }

    private function hall(string $id, bool $assigned = true, string $status = 'available', bool $typed = true): void
    {
        DB::table('halls')->insert(['id' => $id, 'name' => "Hall {$id}", 'capacity' => 50, 'status' => $status, 'school_branch_id' => 'b']);
        if ($typed) {
            DB::table('school_hall_types')->insert(['id' => "sht-{$id}", 'hall_id' => $id, 'hall_type_id' => 'ht', 'school_branch_id' => 'b']);
        }
        if ($assigned) {
            DB::table('specialty_halls')->insert(['id' => "sh-{$id}", 'specialty_id' => 'swe', 'level_id' => 'l', 'hall_id' => $id, 'school_branch_id' => 'b']);
        }
    }

    private function recommend(array $params = []): array
    {
        return app(SlotRecommendationService::class)->recommend((object) ['id' => 'b'], [
            'day' => 'monday', 'period_duration_id' => 'pd', 'teacher_id' => 't1', 'school_semester_id' => 'ss',
            'start_time' => '08:00', 'end_time' => '11:00', ...$params,
        ]);
    }

    private function times(array $slots): array
    {
        return array_map(fn(array $slot) => $slot['start_time'], $slots);
    }

    public function test_a_slot_is_kept_while_any_specialty_hall_is_free(): void
    {
        $this->hall('h1');
        $this->hall('h2');
        // h1 is taken at 08:00 and both halls at 09:00.
        $this->hallLessons = [
            ['hall_id' => 'h1', 'start_time' => '08:00', 'end_time' => '09:00'],
            ['hall_id' => 'h1', 'start_time' => '09:00', 'end_time' => '10:00'],
            ['hall_id' => 'h2', 'start_time' => '09:00', 'end_time' => '10:00'],
        ];

        $result = $this->recommend();

        $this->assertSame(['08:00', '10:00'], $this->times($result['recommended']));
        $this->assertSame(['09:00'], $this->times($result['unavailable']));
        $this->assertStringContainsString('No hall assigned to this specialty is free', $result['unavailable'][0]['reasons'][0]);
    }

    public function test_only_the_specialty_usable_halls_count(): void
    {
        $this->hall('h1');
        // Free all morning, but not usable for this specialty.
        $this->hall('other', assigned: false);
        $this->hall('closed', status: 'unavailable');
        $this->hall('untyped', typed: false);
        $this->hallLessons = [['hall_id' => 'h1', 'start_time' => '08:00', 'end_time' => '11:00']];

        $result = $this->recommend();

        $this->assertSame([], $result['recommended']);
        $this->assertCount(3, $result['unavailable']);
    }

    public function test_no_usable_specialty_hall_means_no_slot(): void
    {
        $this->hall('other', assigned: false);

        $result = $this->recommend();

        $this->assertSame([], $result['recommended']);
        $this->assertSame('No usable hall is assigned to this specialty', $result['unavailable'][0]['reasons'][0]);
    }

    public function test_without_a_semester_halls_are_not_checked(): void
    {
        $result = $this->recommend(['school_semester_id' => null]);

        $this->assertCount(3, $result['recommended']);
    }
}
