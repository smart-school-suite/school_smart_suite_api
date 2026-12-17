<?php

namespace App\Http\Requests\AdditionalFee;

use Illuminate\Foundation\Http\FormRequest;

class UpdateAdditionalFeeRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'reason' => 'sometimes|nullable|string|min:10|max:1000',
            'additionalfee_category_id' => 'sometimes|nullable|string|exists:additional_fee_categories,id',
            'amount' => [
                'sometimes',
                'nullable',
                'numeric',
                'regex:/^\d{1,6}(\.\d{1,2})?$/',
                'gt:0',
            ],
            'due_date' => 'sometimes|nullable|date|after_or_equal:today'
        ];
    }
}
