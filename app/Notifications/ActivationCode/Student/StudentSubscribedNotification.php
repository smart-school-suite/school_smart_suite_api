<?php

namespace App\Notifications\ActivationCode\Student;

use App\Notifications\Student\Formats;
use App\Notifications\Student\StudentNotification;

/** The student's subscription was activated. In-app, live and push; no email. */
class StudentSubscribedNotification extends StudentNotification
{
    public $tries = 3;
    public $backoff = [60, 300, 600];

    public function __construct(public string $subscriptionExpiry)
    {
        parent::__construct();
    }

    public function type(): string { return 'subscription_activated'; }

    public function title(): string { return 'Subscription activated'; }

    public function body(): string
    {
        $until = Formats::date($this->subscriptionExpiry) ?? $this->subscriptionExpiry;
        return "Your subscription is active until **{$until}**. You now have access to every feature of the app.";
    }
}
