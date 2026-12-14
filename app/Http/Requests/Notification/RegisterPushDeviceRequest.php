<?php

namespace App\Http\Requests\Notification;

use Illuminate\Foundation\Http\FormRequest;

/**
 * What the apps send to register or refresh a push token (see the student
 * app's docs/PUSH_NOTIFICATIONS.md). "device_token" is accepted as an
 * older name for "token".
 */
class RegisterPushDeviceRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (! $this->filled('token') && $this->filled('device_token')) {
            $this->merge(['token' => $this->input('device_token')]);
        }
        if ($this->input('platform') === 'andriod') {
            $this->merge(['platform' => 'android']);
        }
    }

    public function rules(): array
    {
        return [
            'token' => 'required|string|min:20|max:4096',
            'provider' => 'sometimes|string|in:fcm',
            'platform' => 'required|string|in:android,ios',
            'device_id' => 'nullable|string|max:191',
            'device_name' => 'nullable|string|max:191',
            'device_model' => 'nullable|string|max:191',
            'os_version' => 'nullable|string|max:50',
            'app_version' => 'nullable|string|max:50',
            'app_build' => 'nullable|string|max:50',
        ];
    }
}
