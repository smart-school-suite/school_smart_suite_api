<?php

namespace App\Notifications\Student;

/** A resit exam's timetable was published or changed. */
class ResitTimetablePublished extends StudentNotification
{
    public function __construct(
        public string $resitExamId,
        public string $examName,
        public ?string $startDate,
        public bool $updated = false,
    ) {
        parent::__construct();
    }

    public function type(): string { return $this->updated ? 'resit_timetable_updated' : 'resit_timetable_published'; }

    public function title(): string
    {
        return $this->updated ? 'Resit timetable changed' : 'Resit timetable is out';
    }

    public function body(): string
    {
        if ($this->updated) {
            return "The timetable for **{$this->examName}** has been updated. Check the new dates and times of your resits.";
        }
        $start = $this->startDate ? " Resits start on **{$this->startDate}**." : '';
        return "The timetable for **{$this->examName}** is now available.{$start}";
    }

    public function ids(): array { return ['resit_exam_id' => $this->resitExamId]; }

    public function route(): ?string { return "/exam/resit-timetable/{$this->resitExamId}"; }
}
