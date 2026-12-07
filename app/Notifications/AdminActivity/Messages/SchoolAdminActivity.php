<?php

namespace App\Notifications\AdminActivity\Messages;

use App\Notifications\AdminActivity\AdminActivity;
use App\Constant\Authorization\Permissions\SchoolAdmin\SchoolAdminPermissions;

class SchoolAdminActivity extends ResourceActivity
{
    protected static function key(): string
    {
        return 'school_admin';
    }

    protected static function permission(): ?string
    {
        return SchoolAdminPermissions::VIEW;
    }

    protected static function one(?string $name): string
    {
        return 'the administrator ' . AdminActivity::name($name);
    }

    protected static function fieldLabels(): array
    {
        return ['first_name' => 'first name', 'last_name' => 'last name', 'phone' => 'phone number', 'gender_id' => 'gender'];
    }

    protected static function consequence(string $action, bool $many): ?string
    {
        return match ($action) {
            'created' => 'They can now sign in to the dashboard.',
            'deleted' => 'They can no longer sign in to the dashboard.',
            'activated' => 'They can sign in to the dashboard again.',
            'deactivated' => 'They can\'t sign in to the dashboard until they are activated again.',
            default => null,
        };
    }
}
