<?php

namespace Tests\Feature\Announcement;

use App\Http\Requests\Announcement\CreateAnnouncementRequest;
use App\Http\Requests\Announcement\UpdateAnnouncementContentRequest;
use App\Http\Requests\Announcement\UpdateDraftAnnouncement;
use App\Models\Announcement;
use App\Notifications\Announcement\Student\StudentAnnouncementNotification;
use App\Notifications\AnnouncementNotification;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Announcement content is written in the rich text editor: it is sanitized, measured as text and sent as text. */
class AnnouncementRichContentTest extends TestCase
{
    use RefreshDatabase;

    /** Runs a request's sanitizing and validation; returns [validated data, error keys]. */
    private function validateWith(string $class, array $data): array
    {
        /** @var FormRequest $request */
        $request = $class::create('/announcement', 'POST', $data);
        $request->setContainer($this->app)->setRedirector($this->app->make('redirect'));

        try {
            $request->validateResolved();
            return [$request->validated(), []];
        } catch (ValidationException $exception) {
            return [null, array_keys($exception->errors())];
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('labels')->insert(['id' => 'label-info', 'name' => 'info', 'icon' => 'info', 'status' => true, 'color' => '{}']);
    }

    public function test_the_content_is_sanitized_before_it_is_saved(): void
    {
        [$data, $errors] = $this->validateWith(CreateAnnouncementRequest::class, [
            'title' => 'Exam timetable',
            'school_wide' => true,
            'label_id' => 'label-info',
            'content' => '<p>Exams start on <strong>Monday</strong>.</p><script>alert(1)</script><p onclick="x()">Bring your ID.</p>',
        ]);

        $this->assertSame([], $errors);
        $this->assertSame('<p>Exams start on <strong>Monday</strong>.</p><p>Bring your ID.</p>', $data['content']);
    }

    public function test_empty_rich_text_counts_as_missing(): void
    {
        [, $errors] = $this->validateWith(CreateAnnouncementRequest::class, ['title' => 'Exam timetable', 'content' => '<p><br></p>']);
        $this->assertContains('content', $errors);

        // Publishing a draft needs real content too.
        [, $errors] = $this->validateWith(UpdateDraftAnnouncement::class, ['title' => 'Exam timetable', 'status' => 'published', 'content' => '<p> </p>']);
        $this->assertContains('content', $errors);
    }

    public function test_the_limit_counts_visible_text_not_markup(): void
    {
        // 4,000 characters of text inside plenty of markup is fine...
        $html = str_repeat('<p><strong>' . str_repeat('a', 40) . '</strong></p>', 100);
        [, $errors] = $this->validateWith(CreateAnnouncementRequest::class, ['title' => 'Long notice', 'school_wide' => true, 'label_id' => 'label-info', 'content' => $html]);
        $this->assertSame([], $errors);

        // ...5,001 characters of text is not.
        [, $errors] = $this->validateWith(CreateAnnouncementRequest::class, ['title' => 'Too long', 'school_wide' => true, 'content' => '<p>' . str_repeat('a', 5001) . '</p>']);
        $this->assertContains('content', $errors);
    }

    public function test_updating_the_content_allows_as_much_as_creating(): void
    {
        [$data, $errors] = $this->validateWith(UpdateAnnouncementContentRequest::class, ['content' => '<p>' . str_repeat('a', 3000) . '</p><iframe src="x"></iframe>']);

        $this->assertSame([], $errors);
        $this->assertSame('<p>' . str_repeat('a', 3000) . '</p>', $data['content']);
    }

    public function test_notifications_carry_the_text_not_the_html(): void
    {
        DB::table('school_branches')->insert(['id' => 'branch-1', 'name' => 'Main', 'abbreviation' => 'M', 'school_id' => 'school-1']);
        $announcement = new Announcement([
            'title' => 'Exam timetable',
            'content' => '<p>Exams start on <strong>Monday</strong>.</p><ul><li>Bring your ID</li></ul>',
        ]);
        $announcement->id = 'ann-1';
        $person = (object) ['name' => 'Ada'];

        foreach ([new AnnouncementNotification($announcement), new StudentAnnouncementNotification($announcement)] as $notification) {
            $this->assertSame('Exams start on Monday. Bring your ID', $notification->toArray($person)['body']);
            $this->assertContains('Exams start on Monday. Bring your ID', $notification->toMail($person)->introLines);
        }
    }
}
