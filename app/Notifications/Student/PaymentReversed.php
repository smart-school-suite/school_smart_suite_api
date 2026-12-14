<?php

namespace App\Notifications\Student;

/**
 * A recorded payment was reversed (entered by mistake, bounced…), so the
 * amount is owed again. $kind: tuition_fee, additional_fee,
 * registration_fee or resit_fee.
 */
class PaymentReversed extends StudentNotification
{
    protected bool $mail = true;

    private const ROUTES = [
        'tuition_fee' => '/setting/finances/Transaction',
        'additional_fee' => '/setting/finances/AdditionalFee',
        'registration_fee' => '/setting/finances/RegistrationFee',
        'resit_fee' => '/Resit',
    ];

    public function __construct(
        public string $kind,
        public string $label,
        public string $amount,
        public ?string $reference = null,
    ) {
        parent::__construct();
    }

    public function type(): string { return "{$this->kind}_payment_reversed"; }

    public function title(): string { return "Payment reversed: {$this->label}"; }

    public function body(): string
    {
        $ref = $this->reference ? " (ref. {$this->reference})" : '';
        return "Your payment of **{$this->amount}** for {$this->label}{$ref} was reversed by the school, so this amount is due again. Please contact the finance office if you think this is a mistake.";
    }

    public function route(): ?string { return self::ROUTES[$this->kind] ?? '/setting/finances/Transaction'; }
}
