<?php

namespace App\Http\Requests\Announcement;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class CreateAnnouncementRequest extends FormRequest
{
    use AnnouncementRules;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->announcementRules($this->isDraft());
    }

    public function withValidator(Validator $validator): void
    {
        $this->checkAudience($validator, $this->isDraft(), true);
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'audience' => 'Recipient Audience',
        ];
    }
}
