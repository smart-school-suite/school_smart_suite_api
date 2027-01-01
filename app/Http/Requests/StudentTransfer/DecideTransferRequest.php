<?php

namespace App\Http\Requests\StudentTransfer;

use Illuminate\Foundation\Http\FormRequest;

/** Why a transfer request is rejected (required) or cancelled (optional). */
class DecideTransferRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'note' => ($this->routeIs('student-transfers.reject') ? 'required' : 'sometimes|nullable') . '|string|max:2000',
        ];
    }
}
