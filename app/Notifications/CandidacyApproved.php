<?php

namespace App\Notifications;

use App\Models\Election\Election;
use App\Notifications\Student\Formats;
use App\Notifications\Student\StudentNotification;

/** The applicant's candidacy was approved. */
class CandidacyApproved extends StudentNotification
{
    protected bool $mail = true;

    public function __construct(
        public string $roleName,
        public string $electionName,
        public ?string $electionId = null,
    ) {
        parent::__construct();
    }

    public function type(): string { return 'candidacy_approved'; }

    public function title(): string { return 'Your candidacy was approved'; }

    public function body(): string
    {
        return "Your application to run for **{$this->roleName}** in {$this->electionName} has been approved. You are now a candidate. Good luck!";
    }

    public function ids(): array { return ['election_id' => $this->electionId]; }

    public function route(): ?string { return '/setting/election/Application'; }
}
