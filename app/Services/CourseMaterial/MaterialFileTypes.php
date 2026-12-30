<?php

namespace App\Services\CourseMaterial;

/** The documents that can be shared, and how their files are named. */
class MaterialFileTypes
{
    public const MIME_TYPES = [
        'pdf' => 'application/pdf',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    /** The extension of a file name when it is an allowed one, else null. */
    public static function extensionOf(string $filename): ?string
    {
        $extension = strtolower(pathinfo(self::baseName($filename), PATHINFO_EXTENSION));

        return isset(self::MIME_TYPES[$extension]) ? $extension : null;
    }

    /**
     * The name to show and to download under: no folders, no control or
     * reserved characters, not too long, and with its extension. It is never
     * part of a storage key.
     */
    public static function safeName(string $filename, string $extension): string
    {
        $name = pathinfo(self::baseName($filename), PATHINFO_FILENAME);
        $name = preg_replace('/[\p{C}<>:"|?*%\\\\\/]+/u', ' ', mb_scrub($name, 'UTF-8')) ?? '';
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '', " .\t\n");

        return ($name === '' ? 'document' : mb_substr($name, 0, 150)) . '.' . $extension;
    }

    private static function baseName(string $filename): string
    {
        $parts = preg_split('#[\\\\/]#', $filename);

        return trim((string) end($parts));
    }
}
