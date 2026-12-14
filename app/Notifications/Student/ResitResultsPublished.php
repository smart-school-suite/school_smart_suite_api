<?php

namespace App\Notifications\Student;

/** The student's resit results were published. */
class ResitResultsPublished extends StudentNotification
{
    protected bool $mail = true;

    public function __construct(
        public string $resitExamId,
        public string $examName,
    ) {
        parent::__construct();
    }

    public function type(): string { return 'exam_resit_results_available'; }

    public function title(): string { return 'Resit results are out'; }

    public function body(): string
    {
        return "Your results for **{$this->examName}** are now available.";
    }

    public function ids(): array { return ['resit_exam_id' => $this->resitExamId]; }

    public function route(): ?string { return '/Resit'; }
}
