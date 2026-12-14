<?php

namespace App\Notifications\ActivationCode\Student;

use App\Notifications\Student\Formats;
use App\Notifications\Student\StudentNotification;

/** The student's subscription ends soon. In-app, live and push; no email. */
class StudentSubscriptionRenewalReminderNotification extends StudentNotification
{
    public $tries = 3;
    public $backoff = [60, 300, 600];

    public function __construct(public string $expiryDate, public int $daysRemaining)
    {
        parent::__construct();
    }

    public function type(): string { return 'subscription_renewal_reminder'; }

    public function title(): string
    {
        return $this->daysRemaining === 1 ? 'Your subscription ends tomorrow' : "Your subscription ends in {$this->daysRemaining} days";
    }

    public function body(): string
    {
        $on = Formats::date($this->expiryDate) ?? $this->expiryDate;
        $days = $this->daysRemaining === 1 ? '1 day' : "{$this->daysRemaining} days";
        return "Your subscription expires in **{$days}** (on {$on}). Please ask your school to renew it so you keep access to the app.";
    }
}
