<?php

namespace App\Services\ExamTimetable\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * The constraint settings of an exam or resit timetable version, as the
 * workspace edits them: `{ constraints: {...}, configured: [keys] }`. They are
 * stored as sent; the server only reads `configured` for the version list and
 * compares `constraints` with those the timetable was generated with.
 */
class VersionSettings
{
    /** What the version list and the settings endpoint say about a version's settings. */
    public static function summary(Model $version): array
    {
        $generated = $version->generated_settings;

        return [
            'configured_constraints' => array_values($version->settings['configured'] ?? []),
            'has_generated_settings' => $generated !== null,
            // Settings edited after the timetable was generated: the result no longer matches them.
            'settings_changed' => $generated !== null
                && self::comparable($version->settings) != self::comparable($generated),
        ];
    }

    public static function show(Model $version): array
    {
        return [
            'version_id' => $version->id,
            'settings' => $version->settings,
            'generated_settings' => $version->generated_settings,
            ...self::summary($version),
        ];
    }

    /** The validation rules for a settings snapshot under `$field`. */
    public static function rules(string $field = 'settings'): array
    {
        return [
            $field => ['sometimes', 'nullable', 'array'],
            "$field.constraints" => ['sometimes', 'array'],
            "$field.configured" => ['sometimes', 'array'],
            "$field.configured.*" => ['string'],
        ];
    }

    private static function comparable(?array $settings): array
    {
        return self::sorted($settings['constraints'] ?? []);
    }

    private static function sorted(array $value): array
    {
        ksort($value);
        return array_map(fn($item) => is_array($item) ? self::sorted($item) : $item, $value);
    }
}
