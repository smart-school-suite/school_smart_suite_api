<?php

namespace Tests\Feature\SchoolEvent;

use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\SeedsNotificationUsers;
use Tests\TestCase;

/** The school events a student sees in the app (Home), and liking one. */
class StudentSchoolEventsTest extends TestCase
{
    use \Tests\Concerns\ActivatesStudents;
    use RefreshDatabase, SeedsNotificationUsers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedNotificationUsers();

        DB::table('event_categories')->insert(['id' => 'cat-1', 'name' => 'Culture', 'status' => true, 'school_branch_id' => 'branch-1']);
        $this->event('ev-later', now()->addDays(5), now()->addDays(6));
        $this->event('ev-soon', now()->addDay(), now()->addDays(2));
        $this->event('ev-ongoing', now()->subHour(), now()->addHour());
        $this->event('ev-over', now()->subDays(3), now()->subDay());
        $this->event('ev-draft', now()->addDay(), now()->addDays(2), 'draft');
        $this->event('ev-not-invited', now()->addDay(), now()->addDays(2), 'active', []);
        DB::table('school_event_pics')->insert([
            'id' => Str::uuid(), 'event_id' => 'ev-soon', 'object_key' => 'events/ev-soon/1.jpg', 'is_current' => true,
            'position' => 0, 'width' => 1200, 'height' => 800, 'mime_type' => 'image/jpeg', 'size_bytes' => 1000, 'school_branch_id' => 'branch-1', 'created_at' => now(),
        ]);

        $this->activateStudents();
    }

    private function event(string $id, $start, $end, string $status = 'active', array $invitees = ['stu-1', 'stu-2']): void
    {
        DB::table('school_events')->insert([
            'id' => $id, 'title' => "Event $id", 'description' => 'About it', 'location' => 'Main hall', 'organizer' => 'SUG',
            'status' => $status, 'start_date' => $start, 'end_date' => $end, 'published_at' => $status === 'draft' ? null : now()->subDay(),
            'event_category_id' => 'cat-1', 'school_branch_id' => 'branch-1', 'tags' => json_encode([['id' => 't', 'name' => 'Music']]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($invitees as $student) {
            DB::table('event_invitee')->insert([
                'id' => Str::uuid(), 'event_id' => $id, 'actorable_id' => $student,
                'actorable_type' => (new Student())->getMorphClass(), 'school_branch_id' => 'branch-1',
            ]);
        }
    }

    public function test_a_student_gets_their_current_and_upcoming_events_soonest_first(): void
    {
        $events = $this->signIn('student', 'stu-1')
            ->getJson('/api/v1/school-event/student/event-upcoming')
            ->assertOk()
            ->json('data');

        $this->assertSame(['ev-ongoing', 'ev-soon', 'ev-later'], array_column($events, 'event_id'));
        $soon = $events[1];
        $this->assertSame('Culture', $soon['category']);
        $this->assertSame('events/ev-soon/1.jpg', $soon['images'][0]['object_key']);
        $this->assertSame(0, $soon['likes_count']);
        $this->assertFalse($soon['is_liked']);
    }

    public function test_liking_toggles_and_returns_the_new_count(): void
    {
        $liked = $this->signIn('student', 'stu-1')->postJson('/api/v1/school-event/ev-soon/like')->assertOk()->json('data');
        $this->assertSame(['event_id' => 'ev-soon', 'likes_count' => 1, 'is_liked' => true], $liked);

        $events = collect($this->getJson('/api/v1/school-event/student/event-upcoming')->json('data'))->keyBy('event_id');
        $this->assertSame(1, $events['ev-soon']['likes_count']);
        $this->assertTrue($events['ev-soon']['is_liked']);

        $other = $this->signIn('student', 'stu-2')->postJson('/api/v1/school-event/ev-soon/like')->assertOk()->json('data');
        $this->assertSame(2, $other['likes_count']);

        $undone = $this->signIn('student', 'stu-1')->postJson('/api/v1/school-event/ev-soon/like')->assertOk()->json('data');
        $this->assertSame(['event_id' => 'ev-soon', 'likes_count' => 1, 'is_liked' => false], $undone);
    }

    public function test_a_student_cannot_like_an_event_they_are_not_invited_to(): void
    {
        $this->signIn('student', 'stu-1')->postJson('/api/v1/school-event/ev-not-invited/like')->assertForbidden();
        $this->postJson('/api/v1/school-event/ev-draft/like')->assertNotFound();
    }

    public function test_a_student_opens_an_event_they_are_invited_to(): void
    {
        $this->signIn('student', 'stu-1')->postJson('/api/v1/school-event/ev-soon/like')->assertOk();

        $event = $this->getJson('/api/v1/school-event/student/events/ev-soon')->assertOk()->json('data');

        $this->assertSame('ev-soon', $event['event_id']);
        $this->assertSame('Event ev-soon', $event['title']);
        $this->assertSame('Culture', $event['category']);
        $this->assertSame('Main hall', $event['location']);
        $this->assertSame('SUG', $event['organizer']);
        $this->assertSame('events/ev-soon/1.jpg', $event['images'][0]['object_key']);
        $this->assertSame([['id' => 't', 'name' => 'Music']], $event['tags']);
        $this->assertSame(1, $event['likes_count']);
        $this->assertTrue($event['is_liked']);
        // Same shape as an item of the upcoming list.
        $upcoming = collect($this->getJson('/api/v1/school-event/student/event-upcoming')->json('data'))->firstWhere('event_id', 'ev-soon');
        $this->assertSame(array_keys($upcoming), array_keys($event));
    }

    public function test_a_past_event_still_opens(): void
    {
        $this->signIn('student', 'stu-1')
            ->getJson('/api/v1/school-event/student/events/ev-over')
            ->assertOk()
            ->assertJsonPath('data.event_id', 'ev-over');
    }

    public function test_drafts_and_events_the_student_is_not_invited_to_are_not_found(): void
    {
        $this->signIn('student', 'stu-1');
        $this->getJson('/api/v1/school-event/student/events/ev-draft')->assertNotFound();
        $this->getJson('/api/v1/school-event/student/events/ev-not-invited')->assertNotFound();
        $this->getJson('/api/v1/school-event/student/events/no-such-event')->assertNotFound();
    }

    public function test_the_admin_details_count_who_was_invited_per_group(): void
    {
        DB::table('event_invitee')->insert([
            ['id' => Str::uuid(), 'event_id' => 'ev-soon', 'actorable_id' => 'tea-1', 'actorable_type' => (new \App\Models\Teacher())->getMorphClass(), 'school_branch_id' => 'branch-1'],
            ['id' => Str::uuid(), 'event_id' => 'ev-soon', 'actorable_id' => 'adm-1', 'actorable_type' => (new \App\Models\Schooladmin())->getMorphClass(), 'school_branch_id' => 'branch-1'],
        ]);
        DB::table('school_events')->where('id', 'ev-soon')->update(['audience' => json_encode(['school_wide' => true])]);

        $event = $this->signIn('schooladmin', 'adm-1')
            ->getJson('/api/v1/school-event/details/ev-soon')
            ->assertOk()
            ->json('data');

        $this->assertSame(['admins' => 1, 'teachers' => 1, 'students' => 2], $event['invitee_breakdown']);
        $this->assertSame(4, $event['invitee_count']);
        $this->assertTrue($event['school_wide']);

        $other = $this->getJson('/api/v1/school-event/details/ev-not-invited')->assertOk()->json('data');
        $this->assertSame(['admins' => 0, 'teachers' => 0, 'students' => 0], $other['invitee_breakdown']);
        $this->assertFalse($other['school_wide']);
    }
}
