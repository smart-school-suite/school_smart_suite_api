<?php

namespace App\Http\Requests\Announcement;

use App\Http\Requests\Concerns\SanitizesRichText;
use App\Rules\RichTextMax;
use Illuminate\Validation\Validator;

/**
 * Rules shared by creating an announcement and saving or publishing a draft.
 * The content is written in the rich text editor. A draft may be saved with
 * any detail missing; publishing needs a title, content and an audience.
 */
trait AnnouncementRules
{
    use SanitizesRichText;

    /** The content is sanitized before it is validated. */
    protected function richTextFields(): array
    {
        return ['content'];
    }

    protected function isDraft(): bool
    {
        return $this->input('status') === 'draft';
    }

    /** @return array<string, mixed> */
    protected function announcementRules(bool $isDraft): array
    {
        $required = $isDraft ? 'nullable' : 'required';

        return [
            'title' => "{$required}|string|max:150",
            // Up to 5,000 characters of visible text.
            'content' => [$required, 'string', new RichTextMax(5000)],
            'status' => 'nullable|string|in:draft,published,scheduled,active',
            'published_at' => 'nullable|date_format:Y-m-d H:i|after_or_equal:today',
            'category_id' => ['nullable', 'string', 'exists:announcement_categories,id'],
            // A draft may not have its label yet; a published announcement always does.
            'label_id' => [$required, 'string', 'exists:labels,id'],
            'tag_ids' => 'nullable|array',
            'tag_ids.*.tag_id' => 'nullable|string|exists:tags,id',

            'school_wide' => 'nullable|boolean',
            'admin_audience' => 'nullable|array',
            'admin_audience.*.individual_ids' => 'nullable|array',
            'admin_audience.*.individual_ids.*' => 'uuid|exists:school_admins,id',

            'student_audience' => 'nullable|array',
            'student_audience.*.department_ids' => 'nullable|array',
            'student_audience.*.department_ids.*' => 'uuid|exists:departments,id',
            'student_audience.*.specialty_ids' => 'nullable|array',
            'student_audience.*.specialty_ids.*' => 'uuid|exists:specialties,id',
            'student_audience.*.level_ids' => 'nullable|array',
            'student_audience.*.level_ids.*' => 'uuid|exists:levels,id',
            'student_audience.*.individual_ids' => 'nullable|array',
            'student_audience.*.individual_ids.*' => 'uuid|exists:students,id',

            'teacher_audience' => 'nullable|array',
            'teacher_audience.*.department_ids' => 'nullable|array',
            'teacher_audience.*.department_ids.*' => 'uuid|exists:departments,id',
            'teacher_audience.*.specialty_ids' => 'nullable|array',
            'teacher_audience.*.specialty_ids.*' => 'uuid|exists:specialties,id',
            'teacher_audience.*.level_ids' => 'nullable|array',
            'teacher_audience.*.level_ids.*' => 'uuid|exists:levels,id',
            'teacher_audience.*.individual_ids' => 'nullable|array',
            'teacher_audience.*.individual_ids.*' => 'uuid|exists:teachers,id',
        ];
    }

    protected function hasAudience(): bool
    {
        if ($this->boolean('school_wide')) {
            return true;
        }

        foreach (['admin_audience', 'student_audience', 'teacher_audience'] as $key) {
            foreach ((array) $this->input($key, []) as $block) {
                if (collect((array) $block)->flatten()->filter()->isNotEmpty()) {
                    return true;
                }
            }
        }

        return false;
    }

    protected function hasAnyDetail(): bool
    {
        foreach (['title', 'content', 'category_id', 'label_id'] as $field) {
            if ($this->filled($field)) {
                return true;
            }
        }

        return collect((array) $this->input('tag_ids', []))->pluck('tag_id')->filter()->isNotEmpty()
            || $this->hasAudience();
    }

    /** Publishing needs an audience; an empty new draft is refused. */
    protected function checkAudience(Validator $validator, bool $isDraft, bool $draftNeedsDetail): void
    {
        $validator->after(function (Validator $validator) use ($isDraft, $draftNeedsDetail) {
            if ($isDraft) {
                if ($draftNeedsDetail && !$this->hasAnyDetail()) {
                    $validator->errors()->add(
                        'announcement',
                        'Add at least one detail (for example a title, content or audience) before saving a draft.'
                    );
                }
                return;
            }

            if (!$this->hasAudience()) {
                $validator->errors()->add(
                    'audience',
                    'You must select at least one recipient audience (Teachers, School Admins, or Students) for the announcement.'
                );
            }
        });
    }
}
