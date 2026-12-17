<?php

namespace App\Http\Requests\StudentResit;

use Illuminate\Foundation\Http\FormRequest;

class PayResitFeeRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'student_resit_id' => 'required|string|exists:student_resits,id',
            'payment_method' => 'required|string|in:cash,cheque,credit_card,debit_card,bank_transfer',
            'amount' => 'required|numeric|gt:0|max:999999.99'
        ];
    }
}
