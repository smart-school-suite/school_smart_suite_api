<?php

namespace Tests\Feature\SchoolEvent;

use App\Exceptions\AppException;
use App\Services\SchoolEvent\EventCategoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsNotificationUsers;
use Tests\TestCase;

/** What the event category drawer shows: the category, and how its events are used. */
class EventCategoryDetailsTest extends TestCase
{
    use RefreshDatabase, SeedsNotificationUsers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedNotificationUsers();
        DB::table('event_categories')->insert([
            ['id' => 'cat-1', 'name' => 'Culture', 'description' => '<p>Concerts and plays</p>', 'status' => true, 'school_branch_id' => 'branch-1', 'created_at' => now()->subMonth(), 'updated_at' => now()->subMonth()],
            ['id' => 'cat-empty', 'name' => 'Sports', 'description' => null, 'status' => false, 'school_branch_id' => 'branch-1', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'cat-other', 'name' => 'Other branch', 'description' => null, 'status' => true, 'school_branch_id' => 'branch-2', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->event('ev-later', 'scheduled', now()->addDays(5), now()->addDays(6), now()->subDays(4));
        $this->event('ev-soon', 'active', now()->addDay(), now()->addDays(2), now()->subDays(3));
        $this->event('ev-ongoing', 'active', now()->subHour(), now()->addHour(), now()->subDays(2));
        $this->event('ev-over', 'expired', now()->subDays(3), now()->subDay(), now()->subDays(5));
        $this->event('ev-draft', 'draft', null, null, now()->subHour());
        $this->event('ev-elsewhere', 'active', now()->addDay(), now()->addDays(2), now(), 'branch-2', 'cat-other');
    }

    private function event(string $id, string $status, $start, $end, $updated, string $branch = 'branch-1', string $category = 'cat-1'): void
    {
        DB::table('school_events')->insert([
            'id' => $id, 'title' => "Event $id", 'description' => 'About it', 'location' => 'Main hall', 'organizer' => 'SUG',
            'status' => $status, 'start_date' => $start, 'end_date' => $end, 'published_at' => $status === 'draft' ? null : now()->subDay(),
            'event_category_id' => $category, 'school_branch_id' => $branch, 'tags' => json_encode([]),
            'created_at' => $updated, 'updated_at' => $updated,
        ]);
    }

    private function details(string $id): array
    {
        return app(EventCategoryService::class)->getEventCategoryDetails((object) ['id' => 'branch-1'], $id);
    }

    public function test_it_counts_the_category_events_by_state(): void
    {
        $details = $this->details('cat-1');

        $this->assertSame('Culture', $details['name']);
        $this->assertSame('<p>Concerts and plays</p>', $details['description']);
        $this->assertSame(5, $details['overview']['event_count']);
        $this->assertSame(['draft' => 1, 'scheduled' => 1, 'active' => 2, 'expired' => 1], $details['overview']['by_state']);
    }

    public function test_it_says_what_is_on_now_and_what_comes_next(): void
    {
        $overview = $this->details('cat-1')['overview'];

        $this->assertSame(1, $overview['happening_now']);
        $this->assertSame(2, $overview['upcoming']);
        $this->assertSame('ev-soon', $overview['next_event']['id']);
        $this->assertSame('Main hall', $overview['next_event']['location']);
    }

    public function test_it_lists_the_latest_events_first(): void
    {
        $latest = $this->details('cat-1')['overview']['latest'];

        $this->assertSame(['ev-draft', 'ev-ongoing', 'ev-soon', 'ev-later', 'ev-over'], array_column($latest, 'id'));
        $this->assertNull($latest[0]['start_date']);
    }

    public function test_an_unused_category_has_an_empty_overview(): void
    {
        $overview = $this->details('cat-empty')['overview'];

        $this->assertSame(0, $overview['event_count']);
        $this->assertNull($overview['next_event']);
        $this->assertSame([], $overview['latest']);
        $this->assertNull($overview['last_used_at']);
    }

    public function test_another_branch_category_is_not_found(): void
    {
        $this->expectException(AppException::class);
        $this->details('cat-other');
    }
}
