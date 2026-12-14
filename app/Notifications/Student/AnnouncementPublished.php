<?php

namespace App\Notifications\Student;

/** An announcement addressed to the student was published. */
class AnnouncementPublished extends StudentNotification
{
    public function __construct(
        public string $announcementId,
        public string $announcementTitle,
        public string $excerpt,
    ) {
        parent::__construct();
    }

    public function type(): string { return 'announcement'; }

    public function title(): string { return $this->announcementTitle; }

    public function body(): string
    {
        return $this->excerpt !== '' ? $this->excerpt : 'A new announcement has been posted. Open it to read more.';
    }

    public function ids(): array { return ['announcement_id' => $this->announcementId]; }
}
