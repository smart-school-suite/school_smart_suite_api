<?php

namespace Tests\Feature\SemesterTimetable;

use App\Exceptions\AppException;
use App\Jobs\SemesterTimetable\Concerns\CollectsUserErrors;
use App\Jobs\SemesterTimetable\Concerns\GathersGenerationData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Setup problems found while gathering generation data are collected (not
 * thrown) for both generation modes, so the errors drawer can list them.
 */
class GenerationSetupErrorsTest extends TestCase
{
    use RefreshDatabase;

    private function gatherer(): object
    {
        return new class {
            use CollectsUserErrors, GathersGenerationData;

            public object $currentSchool;
            public array $payload = ['school_semester_id' => 'ss', 'version_id' => 'v1'];
            public ?string $versionId = 'v1';
            public array $stored = [];

            public function __construct()
            {
                $this->currentSchool = (object) ['id' => 'b'];
            }

            protected function storeUserErrors(string $versionId, string $schoolSemesterId, array $errors): void
            {
                $this->stored[] = compact('versionId', 'schoolSemesterId', 'errors');
            }

            public function __call($name, $arguments)
            {
                return $this->$name(...$arguments);
            }
        };
    }

    private function specialty(): object
    {
        return (object) ['id' => 'swe', 'specialty_name' => 'Software Engineering', 'level' => (object) ['name' => 'Level 200']];
    }

    private function titles(object $gatherer): array
    {
        return $gatherer->userErrors()->pluck('title')->all();
    }

    private function hall(string $id, string $status = 'available', bool $typed = true): void
    {
        DB::table('halls')->insert(['id' => $id, 'name' => "Hall {$id}", 'capacity' => 50, 'status' => $status, 'school_branch_id' => 'b']);
        if ($typed) {
            DB::table('hall_types')->insertOrIgnore(['id' => 'ht', 'name' => 'Lecture', 'key' => 'lecture.hall']);
            DB::table('school_hall_types')->insert(['id' => "sht-{$id}", 'hall_id' => $id, 'hall_type_id' => 'ht', 'school_branch_id' => 'b']);
        }
    }

    private function assignHall(string $id): void
    {
        DB::table('specialty_halls')->insert(['id' => "sh-{$id}", 'specialty_id' => 'swe', 'level_id' => 'l2', 'hall_id' => $id, 'school_branch_id' => 'b']);
    }

    public function test_no_halls_created(): void
    {
        $gatherer = $this->gatherer();

        $this->assertTrue($gatherer->getHalls('b', $this->specialty())->isEmpty());
        $this->assertSame(['No Halls Created'], $this->titles($gatherer));
        $this->assertSame('/hall', $gatherer->userErrors()->first()['additional_params']['path']);
    }

    public function test_halls_exist_but_none_assigned_to_the_specialty(): void
    {
        $this->hall('h1');
        $gatherer = $this->gatherer();

        $gatherer->getHalls('b', $this->specialty());

        $this->assertSame(['No Halls Assigned to Specialty'], $this->titles($gatherer));
        $this->assertStringContainsString('Software Engineering Level 200', $gatherer->userErrors()->first()['description']);
    }

    public function test_assigned_halls_that_are_unavailable_or_untyped(): void
    {
        $this->hall('h1', 'unavailable');
        $this->assignHall('h1');
        $gatherer = $this->gatherer();
        $gatherer->getHalls('b', $this->specialty());
        $this->assertSame(['No Available Halls'], $this->titles($gatherer));

        $this->hall('h2', 'available', typed: false);
        $this->assignHall('h2');
        $gatherer = $this->gatherer();
        $gatherer->getHalls('b', $this->specialty());
        $this->assertSame(['Halls Have No Type'], $this->titles($gatherer));
    }

    public function test_usable_halls_are_returned_as_halls(): void
    {
        $this->hall('h1');
        $this->assignHall('h1');
        $gatherer = $this->gatherer();

        $this->assertSame(['h1'], $gatherer->getHalls('b', $this->specialty())->pluck('id')->all());
        $this->assertFalse($gatherer->hasUserErrors());
    }

    public function test_no_teachers_assigned_and_no_active_teachers(): void
    {
        $gatherer = $this->gatherer();
        $gatherer->getTeachers('b', $this->specialty());
        $this->assertSame(['No Teachers Assigned'], $this->titles($gatherer));

        DB::table('teachers')->insert(['id' => 't1', 'name' => 'Ada L', 'first_name' => 'Ada', 'last_name' => 'L', 'password' => 'x', 'email' => 'ada@example.test', 'username' => 'ada', 'gender_id' => 'g', 'status' => 'inactive', 'school_branch_id' => 'b']);
        DB::table('teacher_specialty_preferences')->insert(['id' => 'tsp', 'teacher_id' => 't1', 'specialty_id' => 'swe', 'school_branch_id' => 'b']);
        $gatherer = $this->gatherer();
        $gatherer->getTeachers('b', $this->specialty());
        $this->assertSame(['No Active Teachers Available'], $this->titles($gatherer));
    }

    public function test_a_failure_that_was_not_collected_is_stored_for_the_drawer(): void
    {
        $gatherer = $this->gatherer();
        $gatherer->recordFailureForDrawer(new AppException('x', 404, 'No Courses Found', 'No active courses were found.'));

        $this->assertSame('No Courses Found', $gatherer->stored[0]['errors'][0]['title']);
        $this->assertSame('No active courses were found.', $gatherer->stored[0]['errors'][0]['description']);

        // An unexpected crash is stored with a safe message, never the internal one.
        $gatherer = $this->gatherer();
        $gatherer->recordFailureForDrawer(new RuntimeException('SQLSTATE[42S02] secret details'));
        $this->assertSame('Timetable Generation Failed', $gatherer->stored[0]['errors'][0]['title']);
        $this->assertStringNotContainsString('SQLSTATE', $gatherer->stored[0]['errors'][0]['description']);
    }
}
