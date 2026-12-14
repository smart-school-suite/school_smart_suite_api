<?php

namespace App\Notifications;

use App\Models\Election\Election;
use App\Notifications\Student\Formats;
use App\Notifications\Student\StudentNotification;

/** Voting in an election opened. */
class ElectionVotingOpen extends StudentNotification
{
    protected bool $mail = true;

    public string $electionId;
    public string $electionName;
    public ?string $closesOn;

    public function __construct(Election $election)
    {
        parent::__construct();
        $this->electionId = (string) $election->id;
        $this->electionName = ElectionNames::of($election);
        $this->closesOn = Formats::date($election->voting_end);
    }

    public function type(): string { return 'election_voting_open'; }

    public function title(): string { return "Voting is open: {$this->electionName}"; }

    public function body(): string
    {
        $until = $this->closesOn ? " until **{$this->closesOn}**" : '';
        return "Voting for **{$this->electionName}** is open{$until}. Make your voice heard: cast your vote in the app.";
    }

    public function ids(): array { return ['election_id' => $this->electionId]; }

    public function route(): ?string { return '/election/ElectionVoting'; }
}
