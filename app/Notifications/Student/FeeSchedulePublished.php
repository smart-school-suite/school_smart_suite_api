<?php

namespace App\Notifications\Student;

/** The student's tuition payment plan (installments and due dates) was published or changed. */
class FeeSchedulePublished extends StudentNotification
{
    protected bool $mail = true;

    public function __construct(
        public string $feeScheduleId,
        public ?string $academicYear,
        public int $installments,
        public ?string $firstDueDate,
        public bool $updated = false,
    ) {
        parent::__construct();
    }

    public function type(): string { return $this->updated ? 'fee_schedule_updated' : 'fee_schedule_available'; }

    public function title(): string
    {
        return $this->updated ? 'Tuition payment plan updated' : 'Tuition payment plan available';
    }

    public function body(): string
    {
        $year = $this->academicYear ? " for **{$this->academicYear}**" : '';
        $plan = $this->installments === 1 ? '1 installment' : "{$this->installments} installments";
        $first = $this->firstDueDate ? ", the first due on **{$this->firstDueDate}**" : '';
        return $this->updated
            ? "Your tuition payment plan{$year} has changed: {$plan}{$first}. Please check the new due dates."
            : "Your tuition payment plan{$year} is ready: {$plan}{$first}.";
    }

    public function ids(): array { return ['fee_schedule_id' => $this->feeScheduleId]; }

    public function route(): ?string { return '/setting/finances/TuitionFeeStructure'; }
}
