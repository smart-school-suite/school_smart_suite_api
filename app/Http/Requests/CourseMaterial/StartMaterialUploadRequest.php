<?php

namespace App\Http\Requests\CourseMaterial;

use Illuminate\Foundation\Http\FormRequest;

/** What the app says about the file it wants to upload. Allowed types and sizes are checked by MaterialUploads. */
class StartMaterialUploadRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // Made once per chosen file, and sent again on every retry.
            'client_upload_id' => ['required', 'uuid'],
            'filename' => ['required', 'string', 'max:255'],
            'mime_type' => ['required', 'string', 'max:120'],
            'size_bytes' => ['required', 'integer', 'min:1'],
            'title' => ['nullable', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:2000'],
            'publish' => ['sometimes', 'boolean'],
        ];
    }
}
