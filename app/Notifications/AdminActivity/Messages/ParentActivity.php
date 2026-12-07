<?php

namespace App\Notifications\AdminActivity\Messages;

use App\Notifications\AdminActivity\AdminActivity;
use App\Constant\Authorization\Permissions\Parent\ParentPermissions;

class ParentActivity extends ResourceActivity
{
    protected static function key(): string
    {
        return 'parent';
    }

    protected static function permission(): ?string
    {
        return ParentPermissions::VIEW;
    }

    protected static function one(?string $name): string
    {
        return 'the parent ' . AdminActivity::name($name);
    }

    protected static function fieldLabels(): array
    {
        return ['phone' => 'phone number', 'preferred_language' => 'preferred language', 'preferred_contact_method' => 'preferred contact method'];
    }

    protected static function consequence(string $action, bool $many): ?string
    {
        return match ($action) {
            'created' => 'They can now be linked to their children.',
            'deleted' => 'They have been removed from your parent list.',
            default => null,
        };
    }
}
