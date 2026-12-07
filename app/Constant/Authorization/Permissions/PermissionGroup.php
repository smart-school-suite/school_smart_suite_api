<?php

namespace App\Constant\Authorization\Permissions;

use App\Constant\System\Guards;
use ReflectionClass;
use ReflectionClassConstant;

/**
 * A group of related permissions on one business resource, such as students
 * or school expenses.
 *
 * Every public constant of a subclass is a permission name, written
 * "{resource}.{action}" (student.view). That constant is the only place the
 * name is written: seeding, the permission registry, role management and
 * every authorization check read it from here.
 *
 * A subclass describes itself with these protected constants:
 *   RESOURCE     the part before the dot, unique across the registry
 *   LABEL        what an administrator sees, such as "Students"
 *   MODULE       one of PermissionModules
 *   DESCRIPTION  one sentence on what the group covers
 *   GUARD        the guard the permissions belong to (school admins by default)
 *   DETAILS      label and description for each permission whose action is
 *                not one of the standard ones below, and any to reword
 */
abstract class PermissionGroup
{
    protected const GUARD = Guards::SCHOOL_ADMIN;
    protected const DESCRIPTION = '';
    protected const DETAILS = [];

    private const STANDARD_ACTIONS = [
        'view' => ['View', 'See %s.'],
        'create' => ['Create', 'Add new %s.'],
        'update' => ['Update', 'Edit existing %s, including activating and deactivating them.'],
        'delete' => ['Delete', 'Delete %s.'],
        'manage' => ['Manage', 'Make changes to %s.'],
    ];

    /** @var array<class-string, string[]> */
    private static array $names = [];

    public static function resource(): string
    {
        return static::RESOURCE;
    }

    public static function label(): string
    {
        return static::LABEL;
    }

    public static function module(): string
    {
        return static::MODULE;
    }

    public static function guard(): string
    {
        return static::GUARD;
    }

    public static function description(): string
    {
        return static::DESCRIPTION;
    }

    /**
     * Every permission name in the group, in declaration order.
     *
     * @return string[]
     */
    public static function all(): array
    {
        return self::$names[static::class] ??= array_values(array_map(
            fn (ReflectionClassConstant $constant) => $constant->getValue(),
            (new ReflectionClass(static::class))->getReflectionConstants(ReflectionClassConstant::IS_PUBLIC)
        ));
    }

    /**
     * @return PermissionDefinition[]
     */
    public static function definitions(): array
    {
        return array_map(function (string $name) {
            $action = substr($name, strlen(static::RESOURCE) + 1);
            [$label, $description] = static::DETAILS[$name]
                ?? self::standardDetails($action, static::LABEL);

            return new PermissionDefinition(
                name: $name,
                guard: static::GUARD,
                resource: static::RESOURCE,
                action: $action,
                label: $label,
                description: $description,
                group: static::class,
            );
        }, static::all());
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function standardDetails(string $action, string $groupLabel): array
    {
        if (!isset(self::STANDARD_ACTIONS[$action])) {
            // The registry's validation reports the missing DETAILS entry.
            return [ucfirst(str_replace('_', ' ', $action)), ''];
        }
        [$label, $description] = self::STANDARD_ACTIONS[$action];

        return [$label, sprintf($description, mb_strtolower($groupLabel))];
    }

    public static function hasStandardDetails(string $action): bool
    {
        return isset(self::STANDARD_ACTIONS[$action]);
    }
}
