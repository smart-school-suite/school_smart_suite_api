<?php

namespace App\Notifications;

use App\Models\Election\Election;
use App\Notifications\Student\Formats;
use App\Notifications\Student\StudentNotification;

/** The applicant's candidacy was not approved (or withdrawn after approval). */
class CandidacyRejected extends StudentNotification
{
    protected bool $mail = true;

    public function __construct(
        public string $roleName,
        public string $electionName,
        public ?string $electionId = null,
        public ?string $remarks = null,
    ) {
        parent::__construct();
    }

    public function type(): string { return 'candidacy_rejected'; }

    public function title(): string { return 'Your candidacy was not approved'; }

    public function body(): string
    {
        $reason = $this->remarks ? " Reason given: {$this->remarks}" : ' Contact the election organisers if you have questions.';
        return "Your application to run for **{$this->roleName}** in {$this->electionName} was not approved.{$reason}";
    }

    public function ids(): array { return ['election_id' => $this->electionId]; }

    public function route(): ?string { return '/setting/election/Application'; }
}
