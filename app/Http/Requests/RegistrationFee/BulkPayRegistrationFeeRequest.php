<?php

namespace App\Http\Requests\RegistrationFee;

use Illuminate\Foundation\Http\FormRequest;

class BulkPayRegistrationFeeRequest extends FormRequest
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
           'registration_fee' => 'required|array',
            'registration_fee.*.amount' => 'required|numeric|gt:0|max:999999.99',
            'registration_fee.*.registration_fee_id' => 'required|string|exists:registration_fees,id',
            'registration_fee.*.payment_method' => 'required|string|in:cash,cheque,credit_card,debit_card,bank_transfer',
        ];
    }
}
