<?php

namespace Tests\Feature\Announcement;

use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\SeedsNotificationUsers;
use Tests\TestCase;

/** The announcements a student sees in the app (Home), and marking one seen. */
class StudentAnnouncementsTest extends TestCase
{
    use \Tests\Concerns\ActivatesStudents;
    use RefreshDatabase, SeedsNotificationUsers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedNotificationUsers();

        DB::table('labels')->insert([
            ['id' => 'label-urgent', 'name' => 'urgent', 'icon' => 'alert', 'status' => true, 'color' => json_encode(['color_light' => '#fbe6e5', 'color_thick' => '#d9534f'])],
            ['id' => 'label-info', 'name' => 'info', 'icon' => 'info', 'status' => true, 'color' => json_encode(['color_light' => '#dfe5ff', 'color_thick' => '#4345ff'])],
        ]);

        $this->announcement('ann-old', 'label-info', now()->subDays(2));
        $this->announcement('ann-new', 'label-urgent', now()->subHour());
        $this->announcement('ann-draft', 'label-info', null, 'draft');
        $this->announcement('ann-later', 'label-info', now()->addDay(), 'scheduled');
        $this->announcement('ann-expired', 'label-info', now()->subDays(8), 'active', now()->subDay());
        $this->announcement('ann-not-mine', 'label-info', now()->subHour(), 'active', null, []);
        $this->announcement('ann-teachers', 'label-info', now()->subHour(), 'active', null, [['tea-1', Teacher::class]]);

        $this->activateStudents();
    }

    private function announcement(string $id, string $label, $publishedAt, string $status = 'active', $expiresAt = null, ?array $to = null): void
    {
        DB::table('announcements')->insert([
            'id' => $id, 'title' => "Title $id", 'content' => "<p>Body of <strong>$id</strong></p>", 'status' => $status,
            'published_at' => $publishedAt, 'expires_at' => $expiresAt ?? $publishedAt?->copy()->addDays(7),
            'label_id' => $label, 'school_branch_id' => 'branch-1', 'tags' => json_encode([['id' => 't-1', 'name' => 'Fees']]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($to ?? [['stu-1', Student::class], ['stu-2', Student::class]] as [$recipient, $class]) {
            DB::table('announcement_recipients')->insert([
                'id' => Str::uuid(), 'announcement_id' => $id, 'recipient_id' => $recipient,
                'recipient_type' => (new $class())->getMorphClass(), 'school_branch_id' => 'branch-1',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function test_a_student_gets_their_published_announcements_newest_first(): void
    {
        $rows = $this->signIn('student', 'stu-1')
            ->getJson('/api/v1/announcement/student/announcements')
            ->assertOk()
            ->json('data');

        $this->assertSame(['ann-new', 'ann-old'], array_column($rows, 'announcement_id'));
        $this->assertNull($rows[0]['seen_at']);
        $this->assertSame('Title ann-new', $rows[0]['announcement']['title']);
        $this->assertSame('urgent', $rows[0]['announcement']['announcement_label']['name']);
        $this->assertSame('#d9534f', $rows[0]['announcement']['announcement_label']['color']['color_thick']);
        $this->assertSame('Fees', $rows[0]['announcement']['tags'][0]['name']);
    }

    public function test_the_label_filter_keeps_only_that_label(): void
    {
        $rows = $this->signIn('student', 'stu-1')
            ->getJson('/api/v1/announcement/student/announcements/label/label-urgent')
            ->assertOk()
            ->json('data');

        $this->assertSame(['ann-new'], array_column($rows, 'announcement_id'));
    }

    public function test_marking_an_announcement_seen_is_per_student_and_keeps_the_first_time(): void
    {
        $first = $this->signIn('student', 'stu-1')
            ->postJson('/api/v1/announcement/student/announcements/ann-new/seen')
            ->assertOk()
            ->json('data.seen_at');
        $this->assertNotNull($first);

        $this->travel(5)->minutes();
        $again = $this->postJson('/api/v1/announcement/student/announcements/ann-new/seen')->assertOk()->json('data.seen_at');
        $this->assertSame($first, $again);

        $rows = $this->getJson('/api/v1/announcement/student/announcements')->json('data');
        $this->assertNotNull($rows[0]['seen_at']);

        $other = $this->signIn('student', 'stu-2')->getJson('/api/v1/announcement/student/announcements')->json('data');
        $this->assertNull($other[0]['seen_at']);
    }

    public function test_a_student_cannot_mark_an_announcement_they_did_not_receive(): void
    {
        $this->signIn('student', 'stu-1')
            ->postJson('/api/v1/announcement/student/announcements/ann-not-mine/seen')
            ->assertNotFound();
        $this->postJson('/api/v1/announcement/student/announcements/ann-draft/seen')->assertNotFound();
    }
}
