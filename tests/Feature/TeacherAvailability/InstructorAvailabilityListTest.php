<?php

namespace Tests\Feature\TeacherAvailability;

use App\Services\Teacher\TeacherPreferedTeachingTimeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\SeedsNotificationUsers;
use Tests\TestCase;

/** The teacher availability table: each row names its teacher well enough for an avatar with initials. */
class InstructorAvailabilityListTest extends TestCase
{
    use RefreshDatabase, SeedsNotificationUsers;

    public function test_each_availability_carries_the_teachers_first_and_last_name(): void
    {
        $this->seedNotificationUsers();
        // The school semester is not what this test is about: its row is left out.
        Schema::disableForeignKeyConstraints();
        DB::table('teacher_availabilities')->insert([
            'id' => 'av-1', 'school_branch_id' => 'branch-1', 'school_semester_id' => 'sem-1', 'teacher_id' => 'tea-1',
        ]);
        Schema::enableForeignKeyConstraints();

        $rows = app(TeacherPreferedTeachingTimeService::class)->getInstructorAvailabilities((object) ['id' => 'branch-1']);

        $this->assertCount(1, $rows);
        $this->assertSame(
            ['name' => 'Ada L', 'first_name' => 'Ada', 'last_name' => 'L', 'username' => 'ada'],
            array_intersect_key($rows->first(), array_flip(['name', 'first_name', 'last_name', 'username'])),
        );
    }
}
