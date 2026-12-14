<?php

namespace App\Notifications;

use App\Models\Election\Election;
use App\Notifications\Student\Formats;
use App\Notifications\Student\StudentNotification;

/** The candidate won a position. */
class ElectionWinner extends StudentNotification
{
    protected bool $mail = true;

    public function __construct(
        public string $roleName,
        public string $electionName,
        public ?string $electionId = null,
    ) {
        parent::__construct();
    }

    public function type(): string { return 'election_winner'; }

    public function title(): string { return 'Congratulations, you won!'; }

    public function body(): string
    {
        return "You have been elected **{$this->roleName}** in {$this->electionName}. Congratulations, and thank you for running!";
    }

    public function ids(): array { return ['election_id' => $this->electionId]; }

    public function route(): ?string { return '/setting/election/ElectionResult'; }
}
