<?php

namespace App\Http\Requests\AdditionalFee;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateAdditionalFeeRequest extends FormRequest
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
           'reason' => 'required|string',
           'amount' => [
                'required',
                'numeric',
                'regex:/^\d{1,6}(\.\d{1,2})?$/',
                'min:0',
            ],
           'additionalfee_category_id' => ['required', 'string', Rule::exists('additional_fee_categories', 'id')->where('status', 'active')],
           'student_id' => 'required|string|exists:students,id',
           // Left out: the billing day plus the default due period setting.
           'due_date' => 'sometimes|nullable|date|after_or_equal:today'
        ];
    }

    public function messages(): array
    {
        return [
            'additionalfee_category_id.exists' => 'This fee category is inactive or no longer exists. Activate it before billing students.',
        ];
    }
}
