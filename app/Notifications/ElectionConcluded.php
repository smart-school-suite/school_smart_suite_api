<?php

namespace App\Notifications;

use App\Models\Election\Election;
use App\Notifications\Student\Formats;
use App\Notifications\Student\StudentNotification;

/** An election's results were published. */
class ElectionConcluded extends StudentNotification
{
    protected bool $mail = true;

    public ?string $electionId;
    public string $electionName;

    public function __construct(Election|string $election)
    {
        parent::__construct();
        $this->electionId = $election instanceof Election ? (string) $election->id : null;
        $this->electionName = $election instanceof Election ? ElectionNames::of($election) : $election;
    }

    public function type(): string { return 'election_results_published'; }

    public function title(): string { return "Results are out: {$this->electionName}"; }

    public function body(): string
    {
        return "The results of **{$this->electionName}** have been published. See who was elected.";
    }

    public function ids(): array { return ['election_id' => $this->electionId]; }

    public function route(): ?string { return '/setting/election/ElectionResult'; }
}
