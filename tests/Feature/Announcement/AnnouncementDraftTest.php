<?php

namespace Tests\Feature\Announcement;

use App\Exceptions\AppException;
use App\Http\Requests\Announcement\CreateAnnouncementRequest;
use App\Http\Requests\Announcement\UpdateDraftAnnouncement;
use App\Models\Announcement;
use App\Models\Schooladmin;
use App\Models\Student;
use App\Services\Announcement\CreateAnnouncementService;
use App\Services\Announcement\UpdateDraftAnnouncementService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\SeedsNotificationUsers;
use Tests\TestCase;

/** Drafts can be saved part-way, keep their audience, and publish to the same people a new announcement would reach. */
class AnnouncementDraftTest extends TestCase
{
    use RefreshDatabase, SeedsNotificationUsers;

    private object $school;
    private array $author = ['userId' => 'adm-1', 'userType' => Schooladmin::class];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->seedNotificationUsers();
        $this->school = (object) ['id' => 'branch-1'];
    }

    /** Runs a request's sanitizing and validation; returns the error keys. */
    private function errorsFor(string $class, array $data): array
    {
        /** @var FormRequest $request */
        $request = $class::create('/announcement', 'POST', $data);
        $request->setContainer($this->app)->setRedirector($this->app->make('redirect'));

        try {
            $request->validateResolved();
            return [];
        } catch (ValidationException $exception) {
            return array_keys($exception->errors());
        }
    }

    private function draft(array $data = []): Announcement
    {
        return app(CreateAnnouncementService::class)->createAnnouncement($this->school, $this->author, $data + [
            'title' => 'Sports day',
            'status' => 'draft',
        ]);
    }

    private function students(): array
    {
        return [['individual_ids' => ['stu-1'], 'department_ids' => [], 'specialty_ids' => [], 'level_ids' => []]];
    }

    public function test_a_draft_can_be_saved_with_only_some_details(): void
    {
        $this->assertSame([], $this->errorsFor(CreateAnnouncementRequest::class, ['status' => 'draft', 'title' => 'Sports day']));
        $this->assertSame([], $this->errorsFor(CreateAnnouncementRequest::class, ['status' => 'draft', 'content' => '<p>Bring water.</p>']));
        $this->assertSame([], $this->errorsFor(UpdateDraftAnnouncement::class, ['announcement_id' => $this->draft()->id, 'status' => 'draft', 'title' => null]));
    }

    public function test_an_empty_draft_is_refused(): void
    {
        $this->assertContains('announcement', $this->errorsFor(CreateAnnouncementRequest::class, ['status' => 'draft', 'content' => '<p><br></p>']));
    }

    public function test_publishing_needs_a_title_content_and_an_audience(): void
    {
        $id = $this->draft()->id;
        $errors = $this->errorsFor(UpdateDraftAnnouncement::class, ['announcement_id' => $id, 'status' => 'published']);
        $this->assertEqualsCanonicalizing(['title', 'content', 'label_id', 'audience'], $errors);

        DB::table('labels')->insert(['id' => 'label-info', 'name' => 'info', 'icon' => 'info', 'status' => true, 'color' => '{}']);
        $errors = $this->errorsFor(CreateAnnouncementRequest::class, ['status' => 'published', 'title' => 'Sports day', 'content' => '<p>Friday.</p>', 'label_id' => 'label-info']);
        $this->assertSame(['audience'], $errors);
    }

    public function test_saving_a_draft_keeps_its_audience_and_content(): void
    {
        $draft = $this->draft();

        app(UpdateDraftAnnouncementService::class)->updateDraftAnnouncement($this->school, $this->author, [
            'announcement_id' => $draft->id,
            'status' => 'draft',
            'content' => '<p>Friday at <strong>2pm</strong>.</p>',
            'student_audience' => $this->students(),
        ]);

        $draft->refresh();
        $this->assertSame('draft', $draft->status);
        $this->assertSame('Sports day', $draft->title);
        $this->assertSame('<p>Friday at <strong>2pm</strong>.</p>', $draft->content);
        $this->assertSame(['stu-1'], json_decode($draft->audience, true)['student_audience'][0]['individual_ids']);
        $this->assertSame(0, DB::table('announcement_recipients')->where('announcement_id', $draft->id)->count());
    }

    public function test_publishing_a_draft_delivers_it_to_its_audience(): void
    {
        $draft = $this->draft(['content' => '<p>Friday.</p>']);

        app(UpdateDraftAnnouncementService::class)->updateDraftAnnouncement($this->school, $this->author, [
            'announcement_id' => $draft->id,
            'status' => 'published',
            'student_audience' => $this->students(),
        ]);

        $draft->refresh();
        $this->assertSame('active', $draft->status);
        $this->assertNotNull($draft->published_at);
        $this->assertNull($draft->notification_sent_at);
        $this->assertSame(
            [['stu-1', (new Student())->getMorphClass()]],
            DB::table('announcement_recipients')->where('announcement_id', $draft->id)->get()->map(fn($r) => [$r->recipient_id, $r->recipient_type])->all(),
        );
    }

    public function test_a_school_wide_draft_reaches_everyone_in_the_branch(): void
    {
        $draft = $this->draft(['content' => '<p>Friday.</p>']);

        app(UpdateDraftAnnouncementService::class)->updateDraftAnnouncement($this->school, $this->author, [
            'announcement_id' => $draft->id,
            'status' => 'published',
            'school_wide' => true,
        ]);

        $this->assertEqualsCanonicalizing(
            ['stu-1', 'stu-2', 'tea-1', 'adm-1'],
            DB::table('announcement_recipients')->where('announcement_id', $draft->id)->pluck('recipient_id')->all(),
        );
        $this->assertSame(['school_wide' => true], json_decode($draft->refresh()->audience, true));
    }

    public function test_a_draft_whose_audience_reaches_nobody_stays_a_draft(): void
    {
        $draft = $this->draft(['content' => '<p>Friday.</p>']);

        try {
            app(UpdateDraftAnnouncementService::class)->updateDraftAnnouncement($this->school, $this->author, [
                'announcement_id' => $draft->id,
                'status' => 'published',
                'student_audience' => [['individual_ids' => ['stu-other']]],
            ]);
            $this->fail('Expected the publish to be refused.');
        } catch (AppException $exception) {
            $this->assertSame('draft', $draft->refresh()->status);
        }
    }
}
