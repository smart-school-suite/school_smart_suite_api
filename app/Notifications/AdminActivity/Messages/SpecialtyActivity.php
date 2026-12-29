<?php

namespace App\Notifications\AdminActivity\Messages;

use App\Models\Specialty;
use App\Notifications\AdminActivity\AdminActivity;
use App\Constant\Authorization\Permissions\Specialty\SpecialtyPermissions;

class SpecialtyActivity extends ResourceActivity
{
    protected static function key(): string
    {
        return 'specialty';
    }

    protected static function permission(): ?string
    {
        return SpecialtyPermissions::VIEW;
    }

    /** "Computer Science (Level 200)": the same name exists once per level. */
    public static function label(Specialty $specialty): string
    {
        $level = $specialty->relationLoaded('level') ? $specialty->level : $specialty->level()->first();
        $levelName = trim((string) ($level?->name ?? ''));

        return trim($specialty->specialty_name) . ($levelName !== '' ? " ({$levelName})" : '');
    }

    /** Created at the chosen level, and copied automatically to other levels. */
    public static function createdAtLevels(Specialty $specialty, array $otherLevelNames): AdminActivity
    {
        $activity = static::created($specialty->id, static::label($specialty));
        if ($otherLevelNames === []) {
            return $activity;
        }

        return new AdminActivity(
            type: $activity->type,
            title: $activity->title,
            message: ':actor created ' . static::one(static::label($specialty)) . '. It was also created automatically for '
                . AdminActivity::count(count($otherLevelNames), 'other level') . ': ' . AdminActivity::names($otherLevelNames, 4) . '. '
                . 'Courses, fees and students can now be linked to them.',
            permission: $activity->permission,
            subject: $activity->subject + ['other_levels' => array_values($otherLevelNames)],
        );
    }

    protected static function one(?string $name): string
    {
        return 'the specialty ' . AdminActivity::name($name);
    }

    protected static function fieldLabels(): array
    {
        return ['specialty_name' => 'name', 'school_fee' => 'tuition fee', 'registration_fee' => 'registration fee', 'level_id' => 'level', 'department_id' => 'department', 'graduation_level' => 'graduation class'];
    }

    protected static function consequence(string $action, bool $many): ?string
    {
        return match ($action) {
            'created' => 'Courses, fees and students can now be linked to it.',
            'deleted' => $many ? 'They have been removed from your specialty list.' : 'It has been removed from your specialty list.',
            'activated' => $many ? 'Students can be enrolled in them again.' : 'Students can be enrolled in it again.',
            'deactivated' => $many ? 'No new students can be enrolled in them until they are activated again.' : 'No new students can be enrolled in it until it is activated again.',
            default => null,
        };
    }
}
