<?php

namespace App\Http\Requests\StudentTransfer;

use Illuminate\Foundation\Http\FormRequest;

/** A request to transfer one of the branch's students to another branch. */
class CreateTransferRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'student_id' => 'required|string',
            'to_school_branch_id' => 'required|string',
            'reason' => 'required|string|max:2000',
        ];
    }
}
