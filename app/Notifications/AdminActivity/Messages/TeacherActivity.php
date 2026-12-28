<?php

namespace App\Notifications\AdminActivity\Messages;

use App\Notifications\AdminActivity\AdminActivity;
use App\Constant\Authorization\Permissions\Teacher\TeacherPermissions;

class TeacherActivity extends ResourceActivity
{
    protected static function key(): string
    {
        return 'teacher';
    }

    protected static function permission(): ?string
    {
        return TeacherPermissions::VIEW;
    }

    protected static function one(?string $name): string
    {
        return 'the teacher ' . AdminActivity::name($name);
    }

    protected static function fieldLabels(): array
    {
        return ['first_name' => 'first name', 'last_name' => 'last name', 'phone' => 'phone number', 'gender_id' => 'gender', 'allowed_level_ids' => 'levels they can teach'];
    }

    protected static function consequence(string $action, bool $many): ?string
    {
        return match ($action) {
            'created' => 'They can now sign in and be assigned courses.',
            'deleted' => 'They no longer work in this branch and can no longer open it in the teacher app. Its past records are kept.',
            'activated' => 'They can use this branch in the teacher app again.',
            'deactivated' => 'They can no longer use this branch in the teacher app until they are activated again.',
            default => null,
        };
    }
}
