<?php

namespace Tests\Feature\Authorization;

use App\Constant\Authorization\DataOwnership;
use App\Constant\Authorization\Roles\SchoolAdminRoles;
use App\Http\Middleware\Authorization\AuthorizeAdminPermission;
use App\Http\Middleware\Authorization\AuthorizePlatformAdmin;
use App\Models\Edumanageadmin;
use App\Models\Schooladmin;
use App\Services\RBAC\PermissionSyncService;
use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Data shared by every school is controlled by SSS platform administrators
 * only; a school's own data by its administrators. See DataOwnership.
 */
class DataOwnershipTest extends TestCase
{
    use RefreshDatabase;

    protected bool $enforcePermissions = true;

    private const READS = ['GET', 'HEAD', 'OPTIONS'];

    public function test_every_table_without_a_school_column_has_a_declared_owner(): void
    {
        $declared = array_merge(
            array_keys(DataOwnership::PLATFORM),
            array_keys(DataOwnership::SCHOOL_THROUGH_PARENT),
            DataOwnership::INTERNAL
        );
        $this->assertSame(count($declared), count(array_unique($declared)), 'a table is declared twice');

        $undeclared = [];
        $schoolScoped = [];
        foreach (Schema::getTableListing() as $table) {
            $table = preg_replace('/^main\./', '', $table);
            $columns = Schema::getColumnListing($table);
            $hasSchool = in_array('school_branch_id', $columns, true) || in_array('school_id', $columns, true);

            if (!$hasSchool && !in_array($table, $declared, true)) {
                $undeclared[] = $table;
            }
            if ($hasSchool && array_key_exists($table, DataOwnership::PLATFORM)) {
                $schoolScoped[] = $table;
            }
        }

        $this->assertSame([], $undeclared, 'Tables shared by every school: add them to DataOwnership');
        $this->assertSame([], $schoolScoped, 'Declared as platform data, but they belong to a school');
    }

    public function test_only_platform_administrators_change_platform_data(): void
    {
        $platform = DataOwnership::platformControllers();
        $open = [];

        foreach (Route::getRoutes() as $route) {
            $controller = ltrim(explode('@', $route->getActionName())[0], '\\');
            if (!isset($platform[$controller]) || array_diff($route->methods(), self::READS) === []) {
                continue;
            }
            if (!in_array(AuthorizePlatformAdmin::ALIAS, $route->gatherMiddleware(), true)) {
                $open[] = implode('|', $route->methods()) . ' ' . $route->uri();
            }
        }

        $this->assertSame([], $open, 'Write routes of platform data a school can call');
    }

    public function test_platform_only_routes_are_about_platform_data(): void
    {
        $platform = DataOwnership::platformControllers();
        $unexpected = [];

        foreach (Route::getRoutes() as $route) {
            if (!in_array(AuthorizePlatformAdmin::ALIAS, $route->gatherMiddleware(), true)) {
                continue;
            }
            $action = ltrim($route->getActionName(), '\\');
            $controller = explode('@', $action)[0];
            if (!isset($platform[$controller])
                && !in_array($controller, DataOwnership::PLATFORM_ACTIONS, true)
                && !in_array($action, DataOwnership::PLATFORM_ACTIONS, true)) {
                $unexpected[] = $route->uri() . ' => ' . $action;
            }
            $this->assertEmpty(
                collect($route->gatherMiddleware())->filter(fn ($m) => is_string($m) && str_starts_with($m, AuthorizeAdminPermission::ALIAS)),
                "{$route->uri()} is platform-only and also takes a school permission"
            );
        }

        $this->assertSame([], $unexpected, 'Platform-only routes outside DataOwnership: school data belongs to schools');
    }

    public function test_a_school_super_admin_reads_but_cannot_change_shared_data_and_the_platform_can(): void
    {
        DB::table('countries')->insert(['id' => 'cm', 'country' => 'Cameroon', 'code' => 'CM', 'currency' => 'XAF', 'official_language' => 'en']);
        DB::table('schools')->insert(['id' => 'school-1', 'name' => 'School', 'type' => 'private', 'country_id' => 'cm']);
        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('school_admins')->insert([
            'id' => 'super', 'first_name' => 'S', 'last_name' => 'A', 'name' => 'S A', 'email' => 's@example.com',
            'password' => 'x', 'username' => 's', 'school_branch_id' => 'branch-1',
        ]);
        DB::table('tags')->insert(['id' => 'tag-1', 'name' => 'Exams', 'status' => 'active']);
        app(PermissionSyncService::class)->sync();
        $super = Schooladmin::query()->findOrFail('super');
        $super->assignRole(SchoolAdminRoles::SCHOOL_SUPER_ADMIN);

        Sanctum::actingAs($super);
        $this->getJson('/api/v1/announcement-tag')->assertOk();
        $this->postJson('/api/v1/announcement-tag', ['name' => 'Mine'])->assertForbidden();
        $this->putJson('/api/v1/announcement-tag/tag-1', ['name' => 'Renamed'])->assertForbidden();
        $this->deleteJson('/api/v1/announcement-tag/tag-1')->assertForbidden();
        $this->postJson('/api/v1/gender/create', ['name' => 'Other'])->assertForbidden();
        $this->assertDatabaseHas('tags', ['id' => 'tag-1', 'name' => 'Exams']);
        $this->assertDatabaseMissing('tags', ['name' => 'Mine']);

        // A platform administrator belongs to no school and still gets through.
        $platformAdmin = (new class extends Edumanageadmin implements AuthenticatableContract {
            use Authenticatable;
        })->forceFill(['id' => 'sss-1']);
        Sanctum::actingAs($platformAdmin);
        $this->postJson('/api/v1/announcement-tag', ['name' => 'Results'])->assertCreated();
        $this->putJson('/api/v1/announcement-tag/tag-1', ['name' => 'Exam period'])->assertSuccessful();
        $this->assertDatabaseHas('tags', ['name' => 'Results']);
        $this->assertDatabaseHas('tags', ['id' => 'tag-1', 'name' => 'Exam period']);
    }
}
