<?php

namespace App\Notifications\Teacher;

use App\Notifications\Student\StudentNotification;

/**
 * What teachers are told about things that concern them. The same shape and
 * channels as student notifications: in the app, live over Ably and as a push.
 *
 * One class for all of them: App\Services\Notification\TeacherNotifier writes
 * the texts, and config/push.php maps each type to a push category.
 */
class TeacherNotification extends StudentNotification
{
    /**
     * @param array<string, ?string> $ids identifiers the app needs, keys ending in "_id"
     * @param ?string $route a screen of the teacher app, or null to let the app pick by type
     * @param bool $email also send it by email
     */
    public function __construct(
        private string $type,
        private string $title,
        private string $body,
        private array $ids = [],
        private ?string $route = null,
        bool $email = false,
    ) {
        parent::__construct();
        $this->mail = $email;
    }

    public function type(): string { return $this->type; }

    public function title(): string { return $this->title; }

    public function body(): string { return $this->body; }

    public function ids(): array { return $this->ids; }

    public function route(): ?string { return $this->route; }

    public function emails(): bool { return $this->mail; }
}
