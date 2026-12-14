<?php

namespace App\Notifications;

use App\Models\Election\Election;
use App\Notifications\Student\Formats;
use App\Notifications\Student\StudentNotification;

/**
 * Applications to run in an election opened. Sent to its participants
 * (students, teachers or admins) and to election managers.
 */
class ElectionApplicationOpen extends StudentNotification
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
        $this->closesOn = Formats::date($election->application_end);
    }

    public function type(): string { return 'election_application_open'; }

    public function title(): string { return "Applications open: {$this->electionName}"; }

    public function body(): string
    {
        $until = $this->closesOn ? " until **{$this->closesOn}**" : '';
        return "Applications for **{$this->electionName}** are open{$until}. If you would like to run for a position, apply in the app.";
    }

    public function ids(): array { return ['election_id' => $this->electionId]; }
}
