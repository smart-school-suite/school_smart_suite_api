<?php

namespace App\Notifications\AdminActivity\Messages;

use App\Notifications\AdminActivity\AdminActivity;

/**
 * Wording shared by the things admins create, update, delete, activate and
 * deactivate. Each feature extends it, names the thing ("department"), says
 * who receives it (a permission) and explains what each action means for the
 * school in plain words.
 *
 *   DepartmentActivity::created($department->id, $department->department_name)
 *   → "Department created"
 *     "Fon Nathalie created the **Science** department. You can now add specialties to it."
 */
abstract class ResourceActivity
{
    /** Machine name used in the notification type, e.g. "department". */
    abstract protected static function key(): string;

    /** Admins with this permission (and super admins) receive the notification. */
    abstract protected static function permission(): ?string;

    /** Lower-case noun, e.g. "department". */
    protected static function noun(): string
    {
        return str_replace('_', ' ', static::key());
    }

    protected static function plural(): string
    {
        return static::noun() . 's';
    }

    /** How one item reads inside a sentence: "the department **Science**". */
    protected static function one(?string $name): string
    {
        return 'the ' . static::noun() . ' ' . AdminActivity::name($name);
    }

    /**
     * A short sentence about what the action means, or null for none.
     * $action is created|updated|deleted|activated|deactivated.
     */
    protected static function consequence(string $action, bool $many): ?string
    {
        return null;
    }

    /** Human labels for changed fields, e.g. ['department_name' => 'name']. */
    protected static function fieldLabels(): array
    {
        return [];
    }

    public static function created(?string $id, ?string $name): AdminActivity
    {
        return static::make('created', ':actor created ' . static::one($name) . '.', $id, $name);
    }

    /**
     * @param array       $changed Field names that were sent for the update.
     * @param string|null $oldName The previous name, to say "renamed … to …".
     */
    public static function updated(?string $id, ?string $name, array $changed = [], ?string $oldName = null): AdminActivity
    {
        $renamed = $oldName !== null && trim($oldName) !== '' && trim($oldName) !== trim((string) $name);

        if ($renamed) {
            $message = ':actor renamed ' . static::one($oldName) . ' to ' . AdminActivity::name($name) . '.';
        } else {
            $fields = static::describeFields($changed);
            $message = $fields !== ''
                ? ':actor updated the ' . $fields . ' of ' . static::one($name) . '.'
                : ':actor updated the details of ' . static::one($name) . '.';
        }

        return static::make('updated', $message, $id, $name);
    }

    public static function deleted(?string $id, ?string $name): AdminActivity
    {
        return static::make('deleted', ':actor deleted ' . static::one($name) . '.', $id, $name);
    }

    public static function activated(?string $id, ?string $name): AdminActivity
    {
        return static::make('activated', ':actor activated ' . static::one($name) . '.', $id, $name);
    }

    public static function deactivated(?string $id, ?string $name): AdminActivity
    {
        return static::make('deactivated', ':actor deactivated ' . static::one($name) . '.', $id, $name);
    }

    /** Several items at once; reads like the single version when there is only one. */
    public static function bulk(string $action, array $names): ?AdminActivity
    {
        $names = array_values(array_filter($names, fn($name) => trim((string) $name) !== ''));
        $count = count($names);

        if ($count === 0) {
            return null;
        }
        if ($count === 1) {
            return match ($action) {
                'created' => static::created(null, $names[0]),
                'updated' => static::updated(null, $names[0]),
                'deleted' => static::deleted(null, $names[0]),
                'activated' => static::activated(null, $names[0]),
                'deactivated' => static::deactivated(null, $names[0]),
            };
        }

        $verb = $action === 'updated' ? 'updated the details of' : $action;
        $message = ":actor {$verb} " . AdminActivity::count($count, static::noun(), static::plural())
            . ': ' . AdminActivity::names($names) . '.';

        return static::make($action, $message, null, null, $count);
    }

    protected static function make(string $action, string $message, ?string $id, ?string $name, int $count = 1): AdminActivity
    {
        $many = $count > 1;
        $consequence = static::consequence($action, $many);
        if ($consequence) {
            $message .= ' ' . $consequence;
        }

        $title = $many
            ? ucfirst(static::plural()) . ' ' . $action
            : ucfirst(static::noun()) . ' ' . $action;

        return new AdminActivity(
            type: static::key() . '_' . $action,
            title: $title,
            message: $message,
            permission: static::permission(),
            subject: array_filter([
                'type' => static::key(),
                'id' => $id,
                'name' => $name !== null ? trim($name) : null,
                'count' => $many ? $count : null,
            ], fn($value) => $value !== null),
        );
    }

    /** ['department_name', 'description'] → "name and description". */
    protected static function describeFields(array $fields): string
    {
        $labels = static::fieldLabels();
        $ignored = ['id', 'school_branch_id', 'created_at', 'updated_at'];

        $words = [];
        foreach ($fields as $field) {
            $field = (string) $field;
            if ($field === '' || in_array($field, $ignored, true) || str_ends_with($field, '_id') && !isset($labels[$field])) {
                continue;
            }
            $words[] = $labels[$field] ?? str_replace('_', ' ', $field);
        }
        $words = array_values(array_unique($words));

        if (count($words) === 0 || count($words) > 4) {
            return '';
        }
        if (count($words) === 1) {
            return $words[0];
        }

        return implode(', ', array_slice($words, 0, -1)) . ' and ' . end($words);
    }
}
