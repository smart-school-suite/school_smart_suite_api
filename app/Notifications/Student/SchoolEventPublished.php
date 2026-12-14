<?php

namespace App\Notifications\Student;

/** The student was invited to a school event. */
class SchoolEventPublished extends StudentNotification
{
    public function __construct(
        public string $eventId,
        public string $eventTitle,
        public ?string $date,
        public ?string $location,
    ) {
        parent::__construct();
    }

    public function type(): string { return 'school_events'; }

    public function title(): string { return "You're invited: {$this->eventTitle}"; }

    public function body(): string
    {
        $when = $this->date ? " on **{$this->date}**" : '';
        $where = $this->location ? " at {$this->location}" : '';
        return "**{$this->eventTitle}** takes place{$when}{$where}. Open the event for the details.";
    }

    public function ids(): array { return ['event_id' => $this->eventId]; }
}
