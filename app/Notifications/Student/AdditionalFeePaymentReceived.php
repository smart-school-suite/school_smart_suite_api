<?php

namespace App\Notifications\Student;

/** An additional fee was paid. */
class AdditionalFeePaymentReceived extends StudentNotification
{
    public function __construct(
        public string $feeId,
        public string $category,
        public string $amount,
        public ?string $reference = null,
    ) {
        parent::__construct();
    }

    public function type(): string { return 'additional_fee_payment_received'; }

    public function title(): string { return "Payment received: {$this->category}"; }

    public function body(): string
    {
        $ref = $this->reference ? " (ref. {$this->reference})" : '';
        return "We received your payment of **{$this->amount}** for {$this->category}{$ref}. This fee is now **paid**.";
    }

    public function ids(): array { return ['additional_fee_id' => $this->feeId, 'transaction_reference' => $this->reference]; }

    public function route(): ?string { return '/setting/finances/AdditionalFee'; }
}
