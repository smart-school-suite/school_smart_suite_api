<?php

namespace App\Http\Requests\Notification;

use App\Services\Push\NotificationCategories;
use Illuminate\Foundation\Http\FormRequest;

class UpdateNotificationPreferencesRequest extends FormRequest
{
    public function rules(): array
    {
        $categories = implode(',', app(NotificationCategories::class)->all());

        return [
            'push_enabled' => 'sometimes|boolean',
            // Keys must be known categories (config/push.php).
            'categories' => $categories === '' ? 'prohibited' : "sometimes|array:{$categories}",
            'categories.*' => 'boolean',
        ];
    }
}
