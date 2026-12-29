<?php

namespace App\Notifications\Student;

/** A resit fee was paid. */
class ResitFeePaymentReceived extends StudentNotification
{
    public function __construct(
        public string $studentResitId,
        public string $course,
        public string $amount,
        public ?string $reference = null,
    ) {
        parent::__construct();
    }

    public function type(): string { return 'resit_fee_payment_received'; }

    public function title(): string { return "Resit fee paid: {$this->course}"; }

    public function body(): string
    {
        $ref = $this->reference ? " (ref. {$this->reference})" : '';
        return "We received **{$this->amount}** for your resit in **{$this->course}**{$ref}. You are registered for this resit.";
    }

    public function ids(): array { return ['student_resit_id' => $this->studentResitId, 'transaction_reference' => $this->reference]; }

    public function route(): ?string { return '/Resit'; }
}
