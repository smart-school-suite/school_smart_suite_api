<?php

namespace Tests\Unit\Authorization;

use App\Constant\Authorization\LegacyPermissionMap;
use App\Constant\Authorization\PermissionRegistry;
use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\SystemRoles;
use App\Constant\System\Guards;
use PHPUnit\Framework\TestCase;

/**
 * The registry is the one list of permissions SSS has. These checks keep it
 * consistent as permissions are added.
 */
class PermissionRegistryTest extends TestCase
{
    public function test_the_registry_has_no_problems(): void
    {
        $this->assertSame([], PermissionRegistry::problems());
    }

    public function test_every_permission_group_class_is_registered(): void
    {
        $base = dirname(__DIR__, 3) . '/app/Constant/Authorization/Permissions';
        $found = [];
        foreach (glob($base . '/*/*.php') as $file) {
            $relative = substr($file, strlen($base) + 1, -4);
            $class = 'App\\Constant\\Authorization\\Permissions\\' . str_replace('/', '\\', $relative);
            if (is_subclass_of($class, PermissionGroup::class)) {
                $found[] = $class;
            }
        }

        $this->assertNotEmpty($found);
        $this->assertEqualsCanonicalizing($found, PermissionRegistry::GROUPS);
    }

    public function test_names_are_unique_and_follow_resource_dot_action(): void
    {
        $names = PermissionRegistry::names(Guards::SCHOOL_ADMIN);

        $this->assertSame(count($names), count(array_unique($names)));
        foreach ($names as $name) {
            $this->assertMatchesRegularExpression('/^[a-z][a-z_]*\.[a-z][a-z_]*$/', $name);
        }
    }

    public function test_every_legacy_permission_maps_to_registry_permissions(): void
    {
        foreach (LegacyPermissionMap::MAP as $legacy => $replacements) {
            $this->assertFalse(PermissionRegistry::has($legacy, Guards::SCHOOL_ADMIN), "{$legacy} is still in the registry");
            foreach ($replacements as $name) {
                $this->assertTrue(PermissionRegistry::has($name, Guards::SCHOOL_ADMIN), "{$legacy} maps to unknown {$name}");
            }
        }
    }

    public function test_the_school_admin_role_gets_everything_but_access_and_school_management(): void
    {
        $permissions = SystemRoles::permissions();
        $schoolAdmin = $permissions['schoolAdmin'];

        foreach (SystemRoles::SCHOOL_ADMIN_EXCLUDED as $name) {
            $this->assertTrue(PermissionRegistry::has($name, Guards::SCHOOL_ADMIN), "excluded {$name} is unknown");
            $this->assertNotContains($name, $schoolAdmin);
        }
        $this->assertCount(
            count(PermissionRegistry::names(Guards::SCHOOL_ADMIN)) - count(SystemRoles::SCHOOL_ADMIN_EXCLUDED),
            $schoolAdmin
        );
        // The super admin passes every check through Gate::before, not stored permissions.
        $this->assertSame([], $permissions['schoolSuperAdmin']);
    }
}
