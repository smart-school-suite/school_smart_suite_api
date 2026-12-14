<?php

namespace App\Http\Requests\Notification;

use Illuminate\Foundation\Http\FormRequest;

/** Sign-out: forget this token, or every token of this device id. */
class UnregisterPushDeviceRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (! $this->filled('token') && $this->filled('device_token')) {
            $this->merge(['token' => $this->input('device_token')]);
        }
    }

    public function rules(): array
    {
        return [
            'token' => 'required_without:device_id|nullable|string|max:4096',
            'device_id' => 'required_without:token|nullable|string|max:191',
        ];
    }
}
