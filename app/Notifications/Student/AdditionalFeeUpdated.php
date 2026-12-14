<?php

namespace App\Notifications\Student;

/** An unpaid additional fee's amount or due date changed. */
class AdditionalFeeUpdated extends StudentNotification
{
    public function __construct(
        public string $feeId,
        public string $category,
        public string $amount,
        public ?string $dueDate,
    ) {
        parent::__construct();
    }

    public function type(): string { return 'additional_fee_updated'; }

    public function title(): string { return "Fee updated: {$this->category}"; }

    public function body(): string
    {
        $due = $this->dueDate ? ", due by **{$this->dueDate}**" : '';
        return "Your {$this->category} fee was updated. It is now **{$this->amount}**{$due}.";
    }

    public function ids(): array { return ['additional_fee_id' => $this->feeId]; }

    public function route(): ?string { return '/setting/finances/AdditionalFee'; }
}
