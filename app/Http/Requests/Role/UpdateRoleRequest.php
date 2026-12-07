<?php

namespace App\Http\Requests\Role;

use Illuminate\Foundation\Http\FormRequest;

class UpdateRoleRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => 'sometimes|string|max:100',
            'description' => 'sometimes|nullable|string|max:500',
            // When given, replaces the role's permissions.
            'permissions' => 'sometimes|array',
            'permissions.*' => 'string|distinct',
        ];
    }
}
