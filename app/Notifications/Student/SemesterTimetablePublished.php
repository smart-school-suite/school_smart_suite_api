<?php

namespace App\Notifications\Student;

/** The class timetable for a semester was published or replaced. */
class SemesterTimetablePublished extends StudentNotification
{
    public function __construct(
        public string $schoolSemesterId,
        public string $semester,
        public bool $updated = false,
    ) {
        parent::__construct();
    }

    public function type(): string { return $this->updated ? 'timetable_updated' : 'timetable_available'; }

    public function title(): string
    {
        return $this->updated ? 'Class timetable changed' : 'Class timetable is out';
    }

    public function body(): string
    {
        return $this->updated
            ? "Your class timetable for the **{$this->semester}** has changed. Please check your new schedule."
            : "Your class timetable for the **{$this->semester}** is now available.";
    }

    public function ids(): array { return ['school_semester_id' => $this->schoolSemesterId]; }

    public function route(): ?string { return '/Schedule'; }
}
