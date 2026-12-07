<?php

namespace App\Http\Requests\Role;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Permissions by id or name, for adding to, removing from or replacing a
 * role's permissions. Replacing accepts an empty list.
 */
class RolePermissionsRequest extends FormRequest
{
    public function rules(): array
    {
        $required = $this->isMethod('put') ? 'present' : 'required';

        return [
            'permissions' => "{$required}|array",
            'permissions.*' => 'string|distinct',
        ];
    }
}
