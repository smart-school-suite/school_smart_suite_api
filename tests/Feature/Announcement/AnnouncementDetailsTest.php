<?php

namespace Tests\Feature\Announcement;

use App\Models\Schooladmin;
use App\Models\Student;
use App\Models\Teacher;
use App\Services\Announcement\AnnouncementCategoryService;
use App\Services\Announcement\AnnouncementService;
use App\Exceptions\AppException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\SeedsNotificationUsers;
use Tests\TestCase;

/** What the details drawers show: an announcement's state, author, audience and reach; a category's announcements. */
class AnnouncementDetailsTest extends TestCase
{
    use RefreshDatabase, SeedsNotificationUsers;

    private object $school;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedNotificationUsers();
        $this->school = (object) ['id' => 'branch-1'];

        DB::table('labels')->insert(['id' => 'label-info', 'name' => 'info', 'icon' => 'info', 'status' => true, 'color' => json_encode(['color_light' => '#dfe5ff', 'color_thick' => '#4345ff'])]);
        DB::table('announcement_categories')->insert([
            ['id' => 'cat-exams', 'name' => 'Exams', 'description' => '<p>Exam notices</p>', 'status' => 'active', 'school_branch_id' => 'branch-1', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'cat-empty', 'name' => 'Sports', 'description' => null, 'status' => 'active', 'school_branch_id' => 'branch-1', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('levels')->insert(['id' => 'lev-200', 'name' => 'Level 200', 'level' => '200', 'program_name' => 'HND', 'level_type_id' => 'lt-1']);
        DB::table('departments')->insert(['id' => 'dep-cs', 'department_name' => 'Computer Science', 'school_branch_id' => 'branch-1']);
        DB::table('specialties')->insert(['id' => 'spe-swe', 'specialty_name' => 'Software Engineering', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'dep-cs', 'level_id' => 'lev-200']);
    }

    /** Stored the way the app stores it: audience and tags JSON-encoded inside an array cast. */
    private function announcement(string $id, string $status, $publishedAt, $expiresAt, array $audience, array $recipients = []): void
    {
        DB::table('announcements')->insert([
            'id' => $id, 'title' => "Title $id", 'content' => '<p>Body</p>', 'status' => $status,
            'published_at' => $publishedAt, 'expires_at' => $expiresAt, 'category_id' => 'cat-exams', 'label_id' => 'label-info',
            'audience' => json_encode(json_encode($audience)), 'tags' => json_encode(json_encode([['id' => 't-1', 'name' => 'Fees']])),
            'school_branch_id' => 'branch-1', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('annoucement_authors')->insert([
            'id' => Str::uuid(), 'authorable_id' => 'adm-1', 'authorable_type' => Schooladmin::class,
            'announcement_id' => $id, 'school_branch_id' => 'branch-1',
        ]);
        foreach ($recipients as [$recipient, $class, $seen]) {
            DB::table('announcement_recipients')->insert([
                'id' => Str::uuid(), 'announcement_id' => $id, 'recipient_id' => $recipient,
                'recipient_type' => (new $class())->getMorphClass(), 'school_branch_id' => 'branch-1',
                'seen_at' => $seen ? now() : null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function overview(string $id): array
    {
        return app(AnnouncementService::class)->getAnnouncementDetails($this->school, $id)->toArray()['overview'];
    }

    public function test_an_active_announcement_names_its_author_audience_and_reach(): void
    {
        $this->announcement('ann', 'active', now()->subDay(), now()->addDays(3), [
            'admin_audience' => [],
            'student_audience' => [['department_ids' => ['dep-cs'], 'specialty_ids' => ['spe-swe'], 'level_ids' => ['lev-200'], 'individual_ids' => ['stu-2']]],
            'teacher_audience' => [['individual_ids' => ['tea-1']]],
        ], [['stu-1', Student::class, true], ['stu-2', Student::class, false], ['tea-1', Teacher::class, true]]);

        $overview = $this->overview('ann');

        $this->assertSame('active', $overview['state']['status']);
        $this->assertTrue($overview['state']['is_visible']);
        $this->assertGreaterThan(2 * 86400, $overview['state']['expires_in_seconds']);
        $this->assertSame(['name' => 'Fon N', 'type' => 'admin'], $overview['author']);
        $this->assertSame('Fees', $overview['tags'][0]['name']);

        $this->assertFalse($overview['audience']['school_wide']);
        [$students, $teachers] = $overview['audience']['groups'];
        $this->assertSame('student', $students['actor']);
        $this->assertSame(['Computer Science'], $students['departments']);
        $this->assertSame(['Software Engineering'], $students['specialties']);
        $this->assertSame(['Level 200'], $students['levels']);
        $this->assertSame(1, $students['individual_count']);
        $this->assertSame(['teacher', 1], [$teachers['actor'], $teachers['individual_count']]);

        $this->assertSame(['total' => 3, 'seen' => 2], array_intersect_key($overview['reach'], ['total' => 0, 'seen' => 0]));
        $this->assertEqualsCanonicalizing(
            [['actor' => 'student', 'total' => 2, 'seen' => 1], ['actor' => 'teacher', 'total' => 1, 'seen' => 1]],
            $overview['reach']['by_actor'],
        );
    }

    public function test_a_draft_and_a_scheduled_announcement_say_what_comes_next(): void
    {
        $this->announcement('draft', 'draft', null, null, ['school_wide' => true]);
        $this->announcement('later', 'scheduled', now()->addHours(5), now()->addDays(5), ['school_wide' => true]);

        $draft = $this->overview('draft');
        $this->assertSame('draft', $draft['state']['status']);
        $this->assertFalse($draft['state']['is_visible']);
        $this->assertNull($draft['state']['publishes_in_seconds']);
        $this->assertTrue($draft['audience']['school_wide']);
        $this->assertSame(0, $draft['reach']['total']);

        $later = $this->overview('later');
        $this->assertSame('scheduled', $later['state']['status']);
        $this->assertEqualsWithDelta(5 * 3600, $later['state']['publishes_in_seconds'], 5);
    }

    public function test_an_active_announcement_past_its_expiry_reads_as_expired(): void
    {
        $this->announcement('old', 'active', now()->subDays(9), now()->subDay(), ['school_wide' => true]);

        $state = $this->overview('old')['state'];
        $this->assertSame('expired', $state['status']);
        $this->assertFalse($state['is_visible']);
        $this->assertNull($state['expires_in_seconds']);
    }

    public function test_category_details_count_its_announcements_by_state(): void
    {
        $this->announcement('a1', 'active', now()->subDay(), now()->addDay(), ['school_wide' => true]);
        $this->announcement('a2', 'active', now()->subDay(), now()->addDay(), ['school_wide' => true]);
        $this->announcement('d1', 'draft', null, null, ['school_wide' => true]);
        $this->announcement('s1', 'scheduled', now()->addDay(), now()->addDays(3), ['school_wide' => true]);

        $details = app(AnnouncementCategoryService::class)->getCategoryDetails($this->school, 'cat-exams');

        $this->assertSame('Exams', $details['name']);
        $this->assertSame(4, $details['overview']['announcement_count']);
        $this->assertSame(['draft' => 1, 'scheduled' => 1, 'active' => 2, 'expired' => 0], $details['overview']['by_state']);
        $this->assertCount(4, $details['overview']['latest']);
        $this->assertSame('info', $details['overview']['latest'][0]['label']);

        $empty = app(AnnouncementCategoryService::class)->getCategoryDetails($this->school, 'cat-empty');
        $this->assertSame(0, $empty['overview']['announcement_count']);
        $this->assertSame([], $empty['overview']['latest']);
    }

    public function test_a_category_of_another_school_is_not_found(): void
    {
        $this->expectException(AppException::class);
        app(AnnouncementCategoryService::class)->getCategoryDetails((object) ['id' => 'branch-2'], 'cat-exams');
    }
}
