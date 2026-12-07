<?php

namespace App\Constant\System;

/**
 * Authentication guard names, as config/auth.php defines them. Spatie stores
 * each role and permission under one of these names, so they must match the
 * guard keys exactly.
 */
class Guards
{
    public const SCHOOL_ADMIN = "schooladmin";
    public const STUDENT = "student";
    public const TEACHER = "teacher";
    public const APP_ADMIN = "appAdmin";

    public static function all(): array
    {
        return [
            self::SCHOOL_ADMIN,
            self::STUDENT,
            self::TEACHER,
            self::APP_ADMIN,
        ];
    }
}
