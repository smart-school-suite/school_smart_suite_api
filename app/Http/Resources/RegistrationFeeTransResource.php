<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RegistrationFeeTransResource extends JsonResource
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
            'transaction_id' => $this->transaction_id,
            'payment_method' => $this->payment_method,
            'amount' => $this->amount,
            'registration_fee_id' => $this->registrationfee_id,
            'registration_fee' => $this->registrationFee->amount ?? null,
            'amount_paid' => $this->registrationFee?->paidAmount(),
            'balance' => $this->registrationFee?->balance(),
            'fee_status' => $this->registrationFee->status ?? null,
            'student_name' => $this->registrationFee->student->name ?? null,
            'first_name' => $this->registrationFee->student->first_name ?? null,
            'last_name' => $this->registrationFee->student->last_name ?? null,
            'username' => $this->registrationFee->student->username ?? null,
            'profile_picture' => $this->registrationFee?->student?->currentAvatar?->object_key,
            'profile_picture_url' => $this->registrationFee?->student?->currentAvatar?->url,
            'level_name' => $this->registrationFee->specialty->level->name ?? null,
            'level' => $this->registrationFee->specialty->level->level ?? null,
            'specialty_name' => $this->registrationFee->specialty->specialty_name ?? null,
            'school_year' => $this->registrationFee?->schoolAcademicYear?->systemAcademicYear?->name,
            'created_at' => $this->created_at ?? null,
            'updated_at' => $this->updated_at ?? null
        ];
    }
}
