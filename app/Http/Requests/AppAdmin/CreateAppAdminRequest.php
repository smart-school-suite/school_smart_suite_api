<?php

namespace App\Http\Requests\AppAdmin;

use Illuminate\Foundation\Http\FormRequest;

class CreateAppAdminRequest extends FormRequest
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
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:150',
            'phone_number' => 'required|string|max:20'
        ];
    }
}
