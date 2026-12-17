<?php

namespace Tests\Feature\SemesterTimetable;

use App\Exceptions\AppException;
use App\Services\SemesterTimetable\SemesterTimetableVersionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A version can be deleted unless it is the active (published) timetable or
 * is still generating; its slots go with it and its results are purged.
 */
class VersionDeletionTest extends TestCase
{
    use RefreshDatabase;

    private object $school;
    private SemesterTimetableVersionService $service;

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

        // Generation results live in MongoDB; record the purge instead.
        $this->service = new class extends SemesterTimetableVersionService {
            public array $purged = [];

            protected function purgeGenerationResults(string $versionId): void
            {
                $this->purged[] = $versionId;
            }
        };
    }

    private function version(string $id, int $number, string $status = 'optimal', bool $active = false): void
    {
        DB::table('timetable_versions')->insert([
            'id' => $id, 'version_number' => $number, 'label' => "Version $number", 'scheduler_status' => $status,
            'school_branch_id' => 'branch-1', 'school_semester_id' => 'ss-1',
            'created_at' => now()->addSeconds($number), 'updated_at' => now(),
        ]);
        if ($active) {
            DB::table('timetable_slots')->insert([
                'id' => "$id-s1", 'version_id' => $id, 'school_branch_id' => 'branch-1', 'day_of_week' => 'monday',
                'start_time' => '08:00:00', 'end_time' => '10:00:00', 'break' => false,
            ]);
        }
    }

    private function assertRefused(string $versionId, string $title, ?object $school = null): void
    {
        try {
            $this->service->deleteVersion($school ?? $this->school, $versionId);
            $this->fail('The version should not have been deleted.');
        } catch (AppException $exception) {
            $this->assertSame($title, $exception->getMessage());
        }
        $this->assertDatabaseHas('timetable_versions', ['id' => $versionId]);
        $this->assertSame([], $this->service->purged);
    }

    public function test_an_inactive_version_is_deleted_and_its_results_purged(): void
    {
        $this->version('v-1', 1, 'failed');
        $this->version('v-2', 2);

        $deleted = $this->service->deleteVersion($this->school, 'v-1');

        $this->assertSame('Version 1', $deleted['label']);
        $this->assertDatabaseMissing('timetable_versions', ['id' => 'v-1']);
        $this->assertDatabaseHas('timetable_versions', ['id' => 'v-2']);
        $this->assertSame(['v-1'], $this->service->purged);
    }

    public function test_the_active_version_is_kept(): void
    {
        $this->version('v-1', 1, 'optimal', active: true);

        $this->assertRefused('v-1', "Active Timetable Version Can't Be Deleted");
        $this->assertDatabaseHas('timetable_slots', ['version_id' => 'v-1']);
    }

    public function test_a_generating_version_is_kept(): void
    {
        $this->version('v-1', 1, 'generating');

        $this->assertRefused('v-1', 'Timetable Version Is Generating');
    }

    public function test_another_schools_version_is_not_found(): void
    {
        $this->version('v-1', 1);

        $this->assertRefused('v-1', 'Timetable Version Not Found', (object) ['id' => 'branch-2']);
    }

    public function test_the_list_marks_the_active_version(): void
    {
        $this->version('v-1', 1, 'optimal', active: true);
        $this->version('v-2', 2);

        $listed = $this->service->getVersionSchoolSemesterId($this->school, 'ss-1')->keyBy('id');

        $this->assertTrue($listed['v-1']['is_active']);
        $this->assertFalse($listed['v-2']['is_active']);
    }
}
