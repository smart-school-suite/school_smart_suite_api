<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdditionalFeeTransactionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $fee = $this->additionFee;
        $student = $fee?->student;
        return [
            'id' => $this->id,
            'transaction_id' => $this->transaction_id,
            'amount' => $this->amount,
            'payment_method' => $this->payment_method,
            'fee_id' => $this->fee_id ?? $fee?->id,
            'additional_fees' => $fee?->amount,
            'amount_paid' => $fee?->paidAmount(),
            'balance' => $fee?->balance(),
            'fee_status' => $fee?->status,
            'reason' => $fee?->reason,
            'due_date' => $fee?->due_date,
            'category' => $fee?->feeCategory?->title,
            'student_name' => $student?->name,
            'first_name' => $student?->first_name,
            'last_name' => $student?->last_name,
            'username' => $student?->username,
            'profile_picture' => $student?->currentAvatar?->object_key,
            'profile_picture_url' => $student?->currentAvatar?->url,
            'specialty_name' => $student?->specialty?->specialty_name,
            'level_name' => $student?->specialty?->level?->name,
            'created_at' => $this->created_at ?? null,
            'updated_at' => $this->updated_at ?? null
        ];
    }
}
