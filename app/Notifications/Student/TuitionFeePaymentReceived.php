<?php

namespace App\Notifications\Student;

/** A tuition fee payment was recorded for the student. */
class TuitionFeePaymentReceived extends StudentNotification
{
    public function __construct(
        public string $tuitionId,
        public string $amount,
        public string $balance,
        public bool $fullyPaid,
        public ?string $reference = null,
    ) {
        parent::__construct();
    }

    public function type(): string { return 'tuition_fee_payment_received'; }

    public function title(): string
    {
        return $this->fullyPaid ? 'Tuition fully paid' : 'Tuition payment received';
    }

    public function body(): string
    {
        $ref = $this->reference ? " (ref. {$this->reference})" : '';
        return $this->fullyPaid
            ? "We received your payment of **{$this->amount}**{$ref}. Your tuition for this academic year is now **fully paid**. Thank you!"
            : "We received your payment of **{$this->amount}**{$ref} towards your tuition. Remaining balance: **{$this->balance}**.";
    }

    public function ids(): array { return ['tuition_id' => $this->tuitionId, 'transaction_reference' => $this->reference]; }

    public function route(): ?string { return '/setting/finances/Transaction'; }
}
