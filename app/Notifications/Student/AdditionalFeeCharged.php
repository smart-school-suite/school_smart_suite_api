<?php

namespace App\Notifications\Student;

/** The student was billed an additional fee (lab fee, ID card…). */
class AdditionalFeeCharged extends StudentNotification
{
    protected bool $mail = true;

    public function __construct(
        public string $feeId,
        public string $category,
        public string $reason,
        public string $amount,
        public ?string $dueDate,
    ) {
        parent::__construct();
    }

    public function type(): string { return 'additional_fee_charged'; }

    public function title(): string { return "New fee: {$this->category}"; }

    public function body(): string
    {
        $reason = trim($this->reason) !== '' && strcasecmp(trim($this->reason), $this->category) !== 0 ? " ({$this->reason})" : '';
        $due = $this->dueDate ? " Please pay by **{$this->dueDate}**." : '';
        return "You have been charged **{$this->amount}** for {$this->category}{$reason}.{$due}";
    }

    public function ids(): array { return ['additional_fee_id' => $this->feeId]; }

    public function route(): ?string { return '/setting/finances/AdditionalFee'; }
}
