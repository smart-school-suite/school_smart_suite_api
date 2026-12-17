<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdditionalFeeResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'amount' => $this->amount ?? null,
            'amount_paid' => $this->paidAmount(),
            'balance' => $this->balance(),
            'status' => $this->status ?? null,
            'student_name' => $this->student->name ?? null,
            'first_name' => $this->student->first_name ?? null,
            'last_name' => $this->student->last_name ?? null,
            'username' => $this->student->username ?? null,
            'profile_picture' => $this->student?->currentAvatar?->object_key,
            'profile_picture_url' => $this->student?->currentAvatar?->url,
            'specialty_name' => $this->specialty->specialty_name ??  null,
            'level_name' => $this->specialty->level->name ?? null,
            'level_number' => $this->specialty->level->level ?? null,
            'due_date' => $this->due_date ?? null,
            'reason' => $this->reason ?? null,
            'category' => $this->feeCategory->title ?? null,
            'additionalfee_category_id' => $this->additionalfee_category_id ?? null,
            // Fields an update would refuse, with the reason (see AdditionalFees::lockedFields).
            'locked_fields' => (object) $this->lockedFields(),
            'created_at' => $this->created_at ?? null,
            'updated_at' => $this->updated_at ?? null
        ];
    }
}
