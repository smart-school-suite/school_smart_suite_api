<?php

namespace App\Notifications\Student;

/** A registration fee payment was recorded. */
class RegistrationFeePaymentReceived extends StudentNotification
{
    public function __construct(
        public string $registrationFeeId,
        public string $amount,
        public ?string $level,
        public ?string $reference = null,
    ) {
        parent::__construct();
    }

    public function type(): string { return 'registration_fee_payment_received'; }

    public function title(): string { return 'Registration fee paid'; }

    public function body(): string
    {
        $for = $this->level ? " for **{$this->level}**" : '';
        $ref = $this->reference ? " (ref. {$this->reference})" : '';
        return "We received your registration fee payment of **{$this->amount}**{$for}{$ref}. Your registration is confirmed.";
    }

    public function ids(): array { return ['registration_fee_id' => $this->registrationFeeId, 'transaction_reference' => $this->reference]; }

    public function route(): ?string { return '/setting/finances/RegistrationFee'; }
}
