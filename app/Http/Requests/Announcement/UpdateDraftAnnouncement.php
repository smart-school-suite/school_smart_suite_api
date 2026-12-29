<?php

namespace App\Http\Requests\Announcement;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** Saves changes to a draft (status "draft") or publishes it. */
class UpdateDraftAnnouncement extends FormRequest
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
        return ['announcement_id' => 'required|string|exists:announcements,id']
            + $this->announcementRules($this->isDraft());
    }

    /** Without a status the draft stays a draft, as the service treats it. */
    protected function isDraft(): bool
    {
        return ($this->input('status') ?? 'draft') === 'draft';
    }

    public function withValidator(Validator $validator): void
    {
        $this->checkAudience($validator, $this->isDraft(), false);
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
