<?php

namespace Tests\Feature\SemesterTimetable;

use App\Exceptions\AppException;
use App\Models\SemesterTimetable\SemesterTimetableVersion;
use App\Services\SemesterTimetable\SemesterTimetableVersionService;
use App\Services\SemesterTimetable\TimetableGenerationDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Constraint settings are kept per timetable version: saved as they are
 * edited, copied (or not) into a new version, and recorded as the settings a
 * timetable was generated with.
 */
class VersionConstraintsTest extends TestCase
{
    use RefreshDatabase;

    private object $school;
    private SemesterTimetableVersionService $service;

    private const SNAPSHOT = [
        'hard_constraints' => ['break_period' => ['mode' => 'none']],
        'soft_constraints' => ['schedule_periods_per_day' => ['enabled' => true, 'max_periods' => 5]],
        'configured' => ['break_period', 'schedule_periods_per_day'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('school_branches')->insert([
            ['id' => 'branch-1', 'name' => 'Main', 'abbreviation' => 'M', 'school_id' => 'school-1'],
            ['id' => 'branch-2', 'name' => 'Other', 'abbreviation' => 'O', 'school_id' => 'school-1'],
        ]);
        DB::table('semesters')->insert(['id' => 'sem-1', 'name' => 'first semester', 'count' => 1, 'program_name' => 'FIS']);
        DB::table('school_semesters')->insert([
            'id' => 'ss-1', 'semester_id' => 'sem-1', 'school_year_id' => 'sy-1', 'school_branch_id' => 'branch-1',
            'start_date' => now()->toDateString(), 'end_date' => now()->addMonths(4)->toDateString(),
        ]);
        $this->school = (object) ['id' => 'branch-1'];
        $this->service = app(SemesterTimetableVersionService::class);
    }

    public function test_a_new_version_starts_empty_on_purpose(): void
    {
        $version = $this->service->createVersion($this->school, ['school_semester_id' => 'ss-1']);

        $this->assertSame(['configured' => []], $version->fresh()->constraints);
        $this->assertNull($version->fresh()->generated_constraints);
    }

    public function test_a_new_version_can_copy_an_earlier_versions_settings(): void
    {
        $first = $this->service->createVersion($this->school, ['school_semester_id' => 'ss-1']);
        $this->service->saveConstraints($this->school, $first->id, self::SNAPSHOT);

        $second = $this->service->createVersion($this->school, ['school_semester_id' => 'ss-1', 'copy_from_version_id' => $first->id]);

        $this->assertSame(2, $second->version_number);
        $this->assertSame(self::SNAPSHOT, $second->fresh()->constraints);
    }

    public function test_settings_are_saved_and_summarised_per_version(): void
    {
        $version = $this->service->createVersion($this->school, ['school_semester_id' => 'ss-1']);
        $saved = $this->service->saveConstraints($this->school, $version->id, self::SNAPSHOT);

        $this->assertSame(self::SNAPSHOT, $saved['constraints']);
        $this->assertSame(['break_period', 'schedule_periods_per_day'], $saved['configured_constraints']);
        $this->assertFalse($saved['has_generated_constraints']);
        $this->assertFalse($saved['constraints_changed']);

        $listed = $this->service->getVersionSchoolSemesterId($this->school, 'ss-1')->first();
        $this->assertSame(['break_period', 'schedule_periods_per_day'], $listed['configured_constraints']);
    }

    public function test_generation_records_the_settings_and_later_edits_are_flagged(): void
    {
        Bus::fake();
        $version = $this->service->createVersion($this->school, ['school_semester_id' => 'ss-1']);

        app(TimetableGenerationDispatcher::class)->dispatch($this->school, [
            'school_semester_id' => 'ss-1',
            'version_id' => $version->id,
            'constraint_snapshot' => self::SNAPSHOT,
        ], (object) ['id' => 'admin-1']);

        $version->refresh();
        $this->assertSame(SemesterTimetableVersion::STATUS_GENERATING, $version->scheduler_status);
        $this->assertSame(self::SNAPSHOT, $version->generated_constraints);
        $this->assertStringNotContainsString('constraint_snapshot', (string) DB::table('system_jobs')->value('payload'));
        $this->assertFalse($this->service->getConstraints($this->school, $version->id)['constraints_changed']);

        $edited = self::SNAPSHOT;
        $edited['hard_constraints']['break_period'] = ['mode' => 'breaks'];
        $this->assertTrue($this->service->saveConstraints($this->school, $version->id, $edited)['constraints_changed']);
    }

    public function test_another_schools_version_is_not_found(): void
    {
        $version = $this->service->createVersion($this->school, ['school_semester_id' => 'ss-1']);

        $this->expectException(AppException::class);
        $this->service->getConstraints((object) ['id' => 'branch-2'], $version->id);
    }
}
