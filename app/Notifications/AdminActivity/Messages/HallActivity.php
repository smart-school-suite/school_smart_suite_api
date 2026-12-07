<?php

namespace App\Notifications\AdminActivity\Messages;

use App\Notifications\AdminActivity\AdminActivity;
use App\Constant\Authorization\Permissions\Hall\HallPermissions;

class HallActivity extends ResourceActivity
{
    protected static function key(): string
    {
        return 'hall';
    }

    protected static function permission(): ?string
    {
        return HallPermissions::VIEW;
    }

    protected static function one(?string $name): string
    {
        return 'the hall ' . AdminActivity::name($name);
    }

    protected static function fieldLabels(): array
    {
        return ['name' => 'name', 'capacity' => 'capacity', 'location' => 'location'];
    }

    protected static function consequence(string $action, bool $many): ?string
    {
        return match ($action) {
            'created' => 'It can now be used for classes and exams.',
            'deleted' => $many ? 'They are no longer available for timetables or exams.' : 'It is no longer available for timetables or exams.',
            'activated' => $many ? 'They can be used for classes and exams again.' : 'It can be used for classes and exams again.',
            'deactivated' => $many ? 'They won\'t be offered for classes or exams until they are activated again.' : 'It won\'t be offered for classes or exams until it is activated again.',
            default => null,
        };
    }
}
