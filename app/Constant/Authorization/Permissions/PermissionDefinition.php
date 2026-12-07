<?php

namespace App\Constant\Authorization\Permissions;

/**
 * One supported permission, with what the frontend needs to show it.
 */
final class PermissionDefinition
{
    public function __construct(
        public readonly string $name,
        public readonly string $guard,
        public readonly string $resource,
        public readonly string $action,
        public readonly string $label,
        public readonly string $description,
        /** @var class-string<PermissionGroup> */
        public readonly string $group,
    ) {}
}
