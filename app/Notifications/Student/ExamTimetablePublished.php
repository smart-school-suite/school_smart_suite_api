<?php

namespace App\Notifications\Student;

/** An exam's timetable was published or changed. */
class ExamTimetablePublished extends StudentNotification
{
    protected bool $mail = true;

    public function __construct(
        public string $examId,
        public string $examName,
        public ?string $startDate,
        public bool $updated = false,
    ) {
        parent::__construct();
    }

    public function type(): string { return $this->updated ? 'exam_timetable_updated' : 'exam_timetable_published'; }

    public function title(): string
    {
        return $this->updated ? "{$this->examName} timetable changed" : "{$this->examName} timetable is out";
    }

    public function body(): string
    {
        if ($this->updated) {
            return "The timetable for **{$this->examName}** has been updated. Check the new dates, times and halls.";
        }
        $start = $this->startDate ? " Exams start on **{$this->startDate}**." : '';
        return "The timetable for **{$this->examName}** is now available.{$start} Good luck with your preparation!";
    }

    public function ids(): array { return ['exam_id' => $this->examId]; }

    public function route(): ?string { return "/exam/exam-timetable/{$this->examId}"; }
}
