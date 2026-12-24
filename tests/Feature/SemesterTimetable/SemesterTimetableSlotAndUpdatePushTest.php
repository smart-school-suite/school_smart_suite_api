<?php

namespace Tests\Feature\SemesterTimetable;

use App\Exceptions\AppException;
use App\Jobs\SemesterTimetable\PushSemesterTimetableUpdated;
use App\Models\Student;
use App\Services\SemesterTimetable\SemesterTimetableSlotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\SeedsNotificationUsers;
use Tests\TestCase;

/**
 * A lesson deleted from a timetable version becomes a free period (joint
 * course lessons, breaks and free periods can't be deleted), and switching
 * the active version tells students by push only.
 */
class SemesterTimetableSlotAndUpdatePushTest extends TestCase
{
    use RefreshDatabase, SeedsNotificationUsers;

    private function days(): array
    {
        return [[
            'day' => 'monday',
            'slots' => [
                ['start_time' => '08:00', 'end_time' => '10:00', 'course_id' => 'algo', 'course_name' => 'Algorithms', 'teacher_id' => 't1', 'hall_id' => 'h1', 'slot_type' => 'regular'],
                ['start_time' => '10:00', 'end_time' => '10:30', 'course_id' => null, 'slot_type' => 'break'],
                ['start_time' => '10:30', 'end_time' => '12:30', 'course_id' => 'eng', 'course_name' => 'English', 'teacher_id' => 't2', 'hall_id' => 'h2', 'slot_type' => 'joint'],
            ],
        ]];
    }

    public function test_a_deleted_lesson_becomes_a_free_period_with_the_same_times(): void
    {
        [$days, $removed] = app(SemesterTimetableSlotService::class)->withoutLesson($this->days(), 'monday', 8 * 60);

        $this->assertSame('Algorithms', $removed['course_name']);
        $slot = $days[0]['slots'][0];
        $this->assertSame(['free', '08:00', '10:00', null, null, null], [$slot['slot_type'], $slot['start_time'], $slot['end_time'], $slot['course_id'], $slot['teacher_id'], $slot['hall_id']]);
        $this->assertSame('joint', $days[0]['slots'][2]['slot_type'], 'other lessons are untouched');
    }

    public function test_joint_course_lessons_breaks_and_missing_lessons_cannot_be_deleted(): void
    {
        $service = app(SemesterTimetableSlotService::class);
        foreach ([[10 * 60 + 30, 422], [10 * 60, 422], [14 * 60, 404]] as [$start, $code]) {
            try {
                $service->withoutLesson($this->days(), 'monday', $start);
                $this->fail("A slot at minute {$start} was deleted.");
            } catch (AppException $e) {
                $this->assertSame($code, $e->getCode());
            }
        }
    }

    public function test_a_version_switch_pushes_to_the_semesters_students_without_an_in_app_notification(): void
    {
        $this->seedNotificationUsers();
        DB::table('semesters')->insert(['id' => 'sem', 'name' => 'First Semester', 'count' => 1, 'program_name' => 'HND']);
        DB::table('school_academic_years')->insert(['id' => 'year-1', 'specialty_id' => 's', 'system_academic_year_id' => 'sys-1', 'school_branch_id' => 'branch-1', 'start_date' => '2026-09-01', 'end_date' => '2027-07-01']);
        DB::table('school_semesters')->insert(['id' => 'ss-1', 'semester_id' => 'sem', 'school_year_id' => 'year-1', 'school_branch_id' => 'branch-1', 'start_date' => '2026-10-01', 'end_date' => '2027-02-01']);
        Student::whereKey('stu-2')->update(['dropout_status' => true]);
        foreach (['stu-1', 'stu-2', 'stu-other'] as $id) {
            $this->device(Student::find($id), "token-{$id}");
        }

        $job = new PushSemesterTimetableUpdated('ss-1');
        $job->handle(app(\App\Services\Push\PushDispatcher::class));
        // A retry of the same job pushes nothing new.
        $job->handle(app(\App\Services\Push\PushDispatcher::class));

        $this->assertSame(['token-stu-1'], $this->push->tokens());
        $message = $this->push->sent[0]['message'];
        $this->assertSame('Class timetable changed', $message->title);
        $this->assertSame('Your class timetable for the First Semester has changed. Please check your new schedule.', $message->body);
        $this->assertSame('timetable_updated', $message->data['type']);
        $this->assertSame(0, DB::table('notifications')->count(), 'push only: nothing in the in-app list');
    }

    public function test_several_lesson_deletes_in_a_row_queue_one_delayed_push(): void
    {
        Queue::fake();

        PushSemesterTimetableUpdated::soon('ss-1');
        PushSemesterTimetableUpdated::soon('ss-1');
        PushSemesterTimetableUpdated::soon('ss-2');

        Queue::assertPushed(PushSemesterTimetableUpdated::class, 2);
        Queue::assertPushed(PushSemesterTimetableUpdated::class, fn ($job) => $job->schoolSemesterId === 'ss-1' && $job->delay !== null);
    }
}
