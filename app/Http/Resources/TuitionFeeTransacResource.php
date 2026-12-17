<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TuitionFeeTransacResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $tuition = $this->tuition;
        $student = $tuition?->student;
        return [
            'id' => $this->id,
            'amount' => $this->amount ?? null,
            'transaction_id' => $this->transaction_id ?? null,
            'payment_method' => $this->payment_method ?? null,
            'tuition_id' => $this->tuition_id,
            // The tuition fee total, the amount paid and what is left after
            // every payment recorded so far (this one included).
            'tuition_fee' => $tuition ? (float) $tuition->tution_fee_total : null,
            'amount_paid' => $tuition?->amount_paid,
            'balance' => $tuition?->amount_left,
            'fee_status' => $tuition?->payment_status,
            'school_year' => $tuition?->schoolAcademicYear?->systemAcademicYear?->name,
            'specialty_name' => $tuition?->specialty?->specialty_name,
            'department_name' => $tuition?->specialty?->department?->department_name,
            'level_name' => $tuition?->specialty?->level?->name,
            'level_number' => $tuition?->specialty?->level?->level,
            'student_name' => $student?->name,
            'first_name' => $student?->first_name,
            'last_name' => $student?->last_name,
            'username' => $student?->username,
            'profile_picture' => $student?->currentAvatar?->object_key ?? $student?->profile_picture,
            'profile_picture_url' => $student?->currentAvatar?->url,
            'created_at' => $this->created_at ?? null,
            'updated_at' => $this->updated_at ?? null
        ];
    }
}
