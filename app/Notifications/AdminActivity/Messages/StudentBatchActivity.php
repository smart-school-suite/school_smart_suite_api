<?php

namespace App\Notifications\AdminActivity\Messages;

use App\Notifications\AdminActivity\AdminActivity;
use App\Constant\Authorization\Permissions\StudentBatch\StudentBatchPermissions;

class StudentBatchActivity extends ResourceActivity
{
    protected static function key(): string
    {
        return 'student_batch';
    }

    protected static function permission(): ?string
    {
        return StudentBatchPermissions::VIEW;
    }

    protected static function one(?string $name): string
    {
        return 'the student batch ' . AdminActivity::name($name);
    }

    protected static function fieldLabels(): array
    {
        return ['name' => 'name'];
    }

    protected static function consequence(string $action, bool $many): ?string
    {
        return match ($action) {
            'created' => 'Students can now be added to it.',
            'deleted' => $many ? 'They have been removed from your batch list.' : 'It has been removed from your batch list.',
            'activated' => $many ? 'Students can be added to them again.' : 'Students can be added to it again.',
            'deactivated' => $many ? 'No new students can be added to them until they are activated again.' : 'No new students can be added to it until it is activated again.',
            default => null,
        };
    }
}
