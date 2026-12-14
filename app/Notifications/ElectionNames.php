<?php

namespace App\Notifications;

use App\Models\Election\Election;

/** What an election is called in notifications. */
final class ElectionNames
{
    public static function of(Election $election): string
    {
        $election->loadMissing('electionType');
        $name = trim((string) ($election->title ?: $election->electionType?->election_title));
        return $name !== '' ? $name : 'the election';
    }
}
