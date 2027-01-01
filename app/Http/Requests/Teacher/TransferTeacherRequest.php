<?php

namespace App\Http\Requests\Teacher;

use Illuminate\Foundation\Http\FormRequest;

class TransferTeacherRequest extends FormRequest
{
    public function rules(): array
    {
        // Whether it is a branch of the same school is checked in TeacherBranchService.
        return ['school_branch_id' => 'required|string'];
    }
}
