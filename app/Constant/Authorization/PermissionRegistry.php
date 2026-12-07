<?php

namespace App\Constant\Authorization;

use App\Constant\Authorization\Permissions\PermissionDefinition;
use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;
use App\Constant\Authorization\Permissions as P;

/**
 * Every permission SSS supports. It is the single source of truth: seeding
 * (PermissionSyncService), role management, direct grants and the
 * permission catalogue the frontend shows all read from it.
 *
 * To add a permission, add a constant to its group class. To add a group,
 * create a PermissionGroup subclass under Permissions/ and list it here.
 * PermissionRegistryTest checks the result is consistent.
 */
final class PermissionRegistry
{
    /** @var array<int, class-string<PermissionGroup>> */
    public const GROUPS = [
        // People
        P\Student\StudentPermissions::class,
        P\Student\StudentBatchPermissions::class,
        P\Parent\ParentPermissions::class,
        P\Teacher\TeacherPermissions::class,
        P\Teacher\TeacherAssignmentPermissions::class,
        P\SchoolAdmin\SchoolAdminPermissions::class,
        // Academics
        P\AcademicYear\AcademicYearPermissions::class,
        P\Semester\SchoolSemesterPermissions::class,
        P\Department\DepartmentPermissions::class,
        P\Specialty\SpecialtyPermissions::class,
        P\Level\LevelPermissions::class,
        P\Course\CoursePermissions::class,
        P\Course\JointCoursePermissions::class,
        P\Hall\HallPermissions::class,
        P\GradeScale\GradeScalePermissions::class,
        P\Promotion\PromotionPermissions::class,
        P\Graduation\GraduationPermissions::class,
        // Timetables
        P\Timetable\TimetablePermissions::class,
        // Exams
        P\Exam\ExamPermissions::class,
        P\Exam\ExamScorePermissions::class,
        P\Exam\ExamResultPermissions::class,
        P\Exam\ExamTimetablePermissions::class,
        P\Resit\ResitPermissions::class,
        P\Resit\ResitScorePermissions::class,
        P\Resit\ResitResultPermissions::class,
        P\Resit\ResitTimetablePermissions::class,
        // Finance
        P\TuitionFee\TuitionFeePermissions::class,
        P\TuitionFee\FeeSchedulePermissions::class,
        P\TuitionFee\FeeWaiverPermissions::class,
        P\RegistrationFee\RegistrationFeePermissions::class,
        P\AdditionalFee\AdditionalFeePermissions::class,
        P\AdditionalFee\AdditionalFeeCategoryPermissions::class,
        P\Resit\ResitFeePermissions::class,
        P\SchoolExpense\SchoolExpensePermissions::class,
        P\SchoolExpense\SchoolExpenseCategoryPermissions::class,
        P\ActivationCode\ActivationCodePermissions::class,
        P\Subscription\SubscriptionPermissions::class,
        // Communication
        P\Announcement\AnnouncementPermissions::class,
        P\Announcement\AnnouncementCategoryPermissions::class,
        P\SchoolEvent\SchoolEventPermissions::class,
        P\SchoolEvent\SchoolEventCategoryPermissions::class,
        // Elections
        P\Election\ElectionPermissions::class,
        P\Election\ElectionApplicationPermissions::class,
        P\Election\ElectionRolePermissions::class,
        // Analytics
        P\Analytics\AnalyticsPermissions::class,
        // Administration
        P\School\SchoolPermissions::class,
        P\SchoolSetting\SchoolSettingPermissions::class,
        P\RBAC\RolePermissions::class,
        P\RBAC\AdminAccessPermissions::class,
        P\SystemJob\SystemJobPermissions::class,
    ];

    /** @var array<string, PermissionDefinition>|null keyed by "guard|name" */
    private static ?array $definitions = null;

    /**
     * @return array<int, class-string<PermissionGroup>>
     */
    public static function groups(?string $guard = null): array
    {
        return array_values(array_filter(
            self::GROUPS,
            fn (string $group) => $guard === null || $group::guard() === $guard
        ));
    }

    /**
     * @return PermissionDefinition[]
     */
    public static function definitions(?string $guard = null): array
    {
        self::$definitions ??= self::build();

        return array_values(array_filter(
            self::$definitions,
            fn (PermissionDefinition $definition) => $guard === null || $definition->guard === $guard
        ));
    }

    /**
     * @return string[]
     */
    public static function names(string $guard): array
    {
        return array_map(fn (PermissionDefinition $d) => $d->name, self::definitions($guard));
    }

    public static function has(string $name, string $guard): bool
    {
        self::$definitions ??= self::build();

        return isset(self::$definitions[$guard . '|' . $name]);
    }

    public static function find(string $name, string $guard): ?PermissionDefinition
    {
        self::$definitions ??= self::build();

        return self::$definitions[$guard . '|' . $name] ?? null;
    }

    /**
     * Problems with the definitions: duplicates, names that don't start with
     * their group's resource, unknown modules, custom actions without a label.
     *
     * @return string[]
     */
    public static function problems(): array
    {
        $problems = [];
        $seenNames = [];
        $seenResources = [];
        $seenLabels = [];

        foreach (self::GROUPS as $group) {
            $guard = $group::guard();
            $resource = $group::resource();

            if (isset($seenResources[$guard][$resource])) {
                $problems[] = "Resource '{$resource}' is used by {$seenResources[$guard][$resource]} and {$group}.";
            }
            $seenResources[$guard][$resource] = $group;

            if (isset($seenLabels[$guard][$group::label()])) {
                $problems[] = "Label '{$group::label()}' is used by more than one group.";
            }
            $seenLabels[$guard][$group::label()] = true;

            if (!isset(PermissionModules::LABELS[$group::module()])) {
                $problems[] = "{$group} has unknown module '{$group::module()}'.";
            }
            if ($group::all() === []) {
                $problems[] = "{$group} declares no permissions.";
            }

            foreach ($group::definitions() as $definition) {
                if (!preg_match('/^' . preg_quote($resource, '/') . '\.[a-z_]+$/', $definition->name)) {
                    $problems[] = "{$definition->name} in {$group} must be written '{$resource}.{action}' in snake_case.";
                }
                if (isset($seenNames[$guard][$definition->name])) {
                    $problems[] = "{$definition->name} is defined more than once.";
                }
                $seenNames[$guard][$definition->name] = true;

                if ($definition->description === '') {
                    $problems[] = "{$definition->name} needs a label and description in {$group}::DETAILS.";
                }
            }
        }

        return $problems;
    }

    /**
     * @return array<string, PermissionDefinition>
     */
    private static function build(): array
    {
        $definitions = [];
        foreach (self::GROUPS as $group) {
            foreach ($group::definitions() as $definition) {
                $definitions[$definition->guard . '|' . $definition->name] = $definition;
            }
        }

        return $definitions;
    }
}
