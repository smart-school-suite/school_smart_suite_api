<?php

namespace App\Notifications\Student;

/** The student's results for an exam were published. */
class ExamResultsPublished extends StudentNotification
{
    protected bool $mail = true;

    public function __construct(
        public string $examId,
        public string $examName,
        public int $resits = 0,
    ) {
        parent::__construct();
    }

    public function type(): string { return 'exam_results_available'; }

    public function title(): string { return "{$this->examName} results are out"; }

    public function body(): string
    {
        $body = "Your results for **{$this->examName}** are now available.";
        if ($this->resits > 0) {
            $courses = $this->resits === 1 ? '1 course' : "{$this->resits} courses";
            $body .= " You have **{$courses}** to resit; see the Resit page for the fees and dates.";
        }
        return $body;
    }

    public function ids(): array { return ['exam_id' => $this->examId]; }

    public function route(): ?string { return "/exam/exam-result/{$this->examId}"; }
}
