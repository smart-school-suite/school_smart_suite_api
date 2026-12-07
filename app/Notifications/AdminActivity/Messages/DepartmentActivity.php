<?php

namespace App\Notifications\AdminActivity\Messages;

use App\Notifications\AdminActivity\AdminActivity;
use App\Constant\Authorization\Permissions\Department\DepartmentPermissions;

class DepartmentActivity extends ResourceActivity
{
    protected static function key(): string
    {
        return 'department';
    }

    protected static function permission(): ?string
    {
        return DepartmentPermissions::VIEW;
    }

    protected static function one(?string $name): string
    {
        return 'the ' . AdminActivity::name($name) . ' department';
    }

    protected static function fieldLabels(): array
    {
        return ['department_name' => 'name'];
    }

    protected static function consequence(string $action, bool $many): ?string
    {
        return match ($action) {
            'created' => 'You can now add specialties to it.',
            'deleted' => $many ? 'They have been removed from your department list.' : 'It has been removed from your department list.',
            'activated' => $many ? 'They can be used again for new specialties.' : 'It can be used again for new specialties.',
            'deactivated' => $many ? 'They stay in your records but can\'t be used for new specialties until they are activated again.' : 'It stays in your records but can\'t be used for new specialties until it is activated again.',
            default => null,
        };
    }
}
