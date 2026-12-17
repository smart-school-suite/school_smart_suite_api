<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentResitTransResource extends JsonResource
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
            'transaction_id' => $this->transaction_id ?? null,
            'course_title' => $this->studentResit->courses->course_title ?? null,
            'amount' =>  $this->amount ?? 0,
            'payment_method' => $this->payment_method ?? null,
            'payment_status' => $this->studentResit->payment_status ?? null,
            'resit_fee' =>  $this->studentResit->fee ?? 0,
            'resit_id' => $this->resitfee_id,
            'course_code' => $this->studentResit->courses->course_code ?? null,
            'exam_name' => $this->studentResit?->exam?->examType?->exam_name,
            'amount_paid' => $this->studentResit?->paidAmount() ?? 0,
            'balance' => $this->studentResit?->balance() ?? 0,
            'student_name' => $this->studentResit->student->name ?? null,
            'first_name' => $this->studentResit->student->first_name ?? null,
            'last_name' => $this->studentResit->student->last_name ?? null,
            'username' => $this->studentResit->student->username ?? null,
            'profile_picture' => $this->studentResit?->student?->currentAvatar?->object_key,
            'profile_picture_url' => $this->studentResit?->student?->currentAvatar?->url,
            'specialty_name' => $this->studentResit->student->specialty->specialty_name ?? null,
            'level_name' => $this->studentResit->student->specialty->level->name ?? null,
            'level' => $this->studentResit->student->specialty->level->level ?? null,
            'created_at' => $this->created_at ?? null,
            'updated_at' => $this->updated_at ?? null
        ];
    }
}
