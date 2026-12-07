<?php

namespace App\Http\Requests\Role;

use Illuminate\Foundation\Http\FormRequest;

class AddUserRoleRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'roles' => 'required|array|min:1',
            'roles.*' => 'string|distinct',
        ];
    }
}
