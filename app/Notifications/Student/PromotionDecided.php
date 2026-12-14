<?php

namespace App\Notifications\Student;

/** The end-of-year decision: promoted to the next level, or repeating. */
class PromotionDecided extends StudentNotification
{
    protected bool $mail = true;

    public function __construct(
        public bool $promoted,
        public ?string $level,
    ) {
        parent::__construct();
    }

    public function type(): string { return $this->promoted ? 'student_promoted' : 'student_repeating'; }

    public function title(): string
    {
        return $this->promoted ? 'Congratulations, you have been promoted!' : 'Your promotion decision';
    }

    public function body(): string
    {
        if ($this->promoted) {
            return $this->level
                ? "You have been promoted to **{$this->level}**. Well done, and good luck in the new academic year!"
                : 'You have been promoted to the next level. Well done!';
        }
        $level = $this->level ? " **{$this->level}**" : ' your current level';
        return "You will repeat{$level} next academic year. Please contact your department if you have questions about this decision.";
    }

    public function route(): ?string { return '/Home'; }
}
