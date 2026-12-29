<?php

namespace App\Notifications\Announcement\Student;

use App\Services\RichText\RichTextSanitizer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use App\Models\Announcement;
class StudentAnnouncementNotification extends Notification
{
    use Queueable;

    protected Announcement $announcement;

    public $tries = 3;

    public $backoff = [60, 300, 600];

    public function __construct(Announcement $announcement)
    {
        $this->announcement = $announcement;
    }

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('New Announcement for You')
            ->greeting("Hello {$notifiable->name},")
            ->line('You have received a new announcement that concerns you.')
            ->line($this->announcement->title)
            ->line($this->plainContent())
            ->action('View Announcement', url("/announcements/{$this->announcement->id}"))
            ->line('Please log in to your account for more details.');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'announcement',
            'title' => $this->announcement->title,
            'body' => $this->plainContent(),
            'id' => $this->announcement->id
        ];
    }

    /** The content is rich text (HTML); notifications show its text. */
    private function plainContent(): string
    {
        $text = RichTextSanitizer::plainText($this->announcement->content);
        return mb_strlen($text) > 300 ? rtrim(mb_substr($text, 0, 299)) . '…' : $text;
    }
}
