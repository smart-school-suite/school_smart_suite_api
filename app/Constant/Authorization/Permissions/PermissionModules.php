<?php

namespace App\Constant\Authorization\Permissions;

/**
 * The top-level sections permission groups are shown under, in display order.
 */
final class PermissionModules
{
    public const PEOPLE = 'people';
    public const ACADEMICS = 'academics';
    public const TIMETABLES = 'timetables';
    public const EXAMS = 'exams';
    public const FINANCE = 'finance';
    public const COMMUNICATION = 'communication';
    public const ELECTIONS = 'elections';
    public const ANALYTICS = 'analytics';
    public const ADMINISTRATION = 'administration';

    public const LABELS = [
        self::PEOPLE => 'People',
        self::ACADEMICS => 'Academics',
        self::TIMETABLES => 'Timetables',
        self::EXAMS => 'Exams & Results',
        self::FINANCE => 'Finance',
        self::COMMUNICATION => 'Communication',
        self::ELECTIONS => 'Elections',
        self::ANALYTICS => 'Analytics',
        self::ADMINISTRATION => 'Administration',
    ];

    public static function label(string $module): string
    {
        return self::LABELS[$module] ?? ucfirst($module);
    }
}
