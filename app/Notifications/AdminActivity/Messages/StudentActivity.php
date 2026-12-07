<?php

namespace App\Notifications\AdminActivity\Messages;

use App\Notifications\AdminActivity\AdminActivity;
use App\Constant\Authorization\Permissions\Student\StudentPermissions;

class StudentActivity extends ResourceActivity
{
    protected static function key(): string
    {
        return 'student';
    }

    protected static function permission(): ?string
    {
        return StudentPermissions::VIEW;
    }

    /** A new student registered in a specialty. */
    public static function registered(?string $id, ?string $name, ?string $specialty): AdminActivity
    {
        $message = ':actor registered the student ' . AdminActivity::name($name)
            . (trim((string) $specialty) !== '' ? ' in ' . AdminActivity::name($specialty) : '') . '.'
            . ' Their account is ready and their fees have been added to their record.';

        return new AdminActivity(
            type: 'student_created',
            title: 'New student registered',
            message: $message,
            permission: static::permission(),
            subject: array_filter(['type' => 'student', 'id' => $id, 'name' => $name]),
        );
    }

    /** Students marked as having dropped out (one or many). */
    public static function markedAsDropout(array $names, ?string $reason = null): ?AdminActivity
    {
        $names = array_values(array_filter($names, fn($name) => trim((string) $name) !== ''));
        if ($names === []) {
            return null;
        }
        $many = count($names) > 1;
        $who = $many
            ? AdminActivity::count(count($names), 'student') . ': ' . AdminActivity::names($names)
            : 'the student ' . AdminActivity::name($names[0]);
        $message = ":actor marked {$who} as " . ($many ? 'dropouts' : 'a dropout') . '.';
        $reason = trim((string) $reason);
        if ($reason !== '') {
            $message .= ' Reason: ' . rtrim($reason, '.') . '.';
        }
        $message .= ' They no longer appear in the active student list and can be reinstated at any time.';

        return new AdminActivity(
            type: 'student_dropout',
            title: $many ? 'Students marked as dropouts' : 'Student marked as dropout',
            message: $message,
            permission: static::permission(),
            subject: ['type' => 'student', 'count' => count($names)] + ($many ? [] : ['name' => $names[0]]),
        );
    }

    /** Dropouts brought back into the active student list. */
    public static function reinstated(array $names): ?AdminActivity
    {
        $names = array_values(array_filter($names, fn($name) => trim((string) $name) !== ''));
        if ($names === []) {
            return null;
        }
        $many = count($names) > 1;
        $who = $many
            ? AdminActivity::count(count($names), 'student') . ': ' . AdminActivity::names($names)
            : 'the student ' . AdminActivity::name($names[0]);

        return new AdminActivity(
            type: 'student_reinstated',
            title: $many ? 'Students reinstated' : 'Student reinstated',
            message: ":actor reinstated {$who}. " . ($many ? 'They are' : 'They are') . ' back in the active student list.',
            permission: static::permission(),
            subject: ['type' => 'student', 'count' => count($names)] + ($many ? [] : ['name' => $names[0]]),
        );
    }

    protected static function one(?string $name): string
    {
        return 'the student ' . AdminActivity::name($name);
    }

    protected static function fieldLabels(): array
    {
        return ['first_name' => 'first name', 'last_name' => 'last name', 'phone' => 'phone number', 'DOB' => 'date of birth', 'gender_id' => 'gender', 'specialty_id' => 'specialty', 'student_batch_id' => 'batch'];
    }

    protected static function consequence(string $action, bool $many): ?string
    {
        return match ($action) {
            'deleted' => $many ? 'Their records have been removed from the school.' : 'Their record has been removed from the school.',
            'activated' => 'They can sign in to the student app again.',
            'deactivated' => 'They can\'t sign in to the student app until they are activated again.',
            default => null,
        };
    }
}
