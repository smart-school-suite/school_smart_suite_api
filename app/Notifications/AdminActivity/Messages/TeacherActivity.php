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
            'deleted' => $many ? 'Their accounts have been removed and they can no longer sign in.' : 'Their account has been removed and they can no longer sign in.',
            'activated' => 'They can sign in again.',
            'deactivated' => 'They can no longer sign in until they are activated again.',
            default => null,
        };
    }
}
