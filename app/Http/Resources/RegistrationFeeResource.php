<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RegistrationFeeResource extends JsonResource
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
            'status' => $this->status ?? null,
            'amount' => $this->amount ?? null,
            'title' => $this->title ?? null,
            'student_id' => $this->student_id,
            'student_name' => $this->student->name ?? null,
            'first_name' => $this->student->first_name ?? null,
            'last_name' => $this->student->last_name ?? null,
            'username' => $this->student->username ?? null,
            'profile_picture' => $this->student?->currentAvatar?->object_key,
            'profile_picture_url' => $this->student?->currentAvatar?->url,
            'level_name' => $this->specialty->level->name ?? null,
            'level_number' => $this->specialty->level->level ?? null,
            'specialty_name' => $this->specialty->specialty_name ?? null,
            'school_academic_year_id' => $this->school_academic_year_id,
            'school_year' => $this->schoolAcademicYear?->systemAcademicYear?->name,
            'amount_paid' => $this->paidAmount(),
            'balance' => $this->balance(),
            // Only when the payments were loaded (the student's own list):
            // when the last payment was recorded.
            'paid_at' => $this->whenLoaded('registrationFeeTransactions', fn () => $this->registrationFeeTransactions->max('created_at')),
            'created_at' => $this->created_at ?? null,
            'updated_at' => $this->updated_at ?? null
        ];
    }
}
