<?php

namespace App\Notifications\Student;

/** The student's graduation was confirmed: they are now an alumnus. */
class Graduated extends StudentNotification
{
    protected bool $mail = true;

    public function __construct(public ?string $specialty) {
        parent::__construct();
    }

    public function type(): string { return 'student_graduated'; }

    public function title(): string { return 'Congratulations, graduate!'; }

    public function body(): string
    {
        $in = $this->specialty ? " in **{$this->specialty}**" : '';
        return "Your graduation{$in} has been confirmed. Congratulations on this achievement, and welcome to the alumni!";
    }

    public function route(): ?string { return '/Home'; }
}
