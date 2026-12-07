<?php

use App\Constant\Authorization\Permissions\RBAC\AdminAccessPermissions;
use App\Constant\Authorization\Permissions\RBAC\RolePermissions;
use App\Http\Controllers\RBAC\PermissionController;
use App\Support\Authorization\AdminCan;
use Illuminate\Support\Facades\Route;

// Permissions are defined in code (PermissionRegistry): there are no routes
// to create, edit or delete them.

Route::get('/', [PermissionController::class, 'getPermission'])
    ->middleware(AdminCan::only(RolePermissions::VIEW, AdminAccessPermissions::VIEW))
    ->name('permissions.index');

Route::get('/registry', [PermissionController::class, 'getPermissionRegistry'])
    ->middleware(AdminCan::only(RolePermissions::VIEW, AdminAccessPermissions::VIEW))
    ->name('permissions.registry');

Route::get('/me', [PermissionController::class, 'getMyPermissions'])
    ->middleware(AdminCan::only())
    ->name('permissions.mine');

Route::get('/assignable-permissions/{schoolAdminId}', [PermissionController::class, 'getAssignablePermissions'])
    ->middleware(AdminCan::only(AdminAccessPermissions::VIEW))
    ->name('assignable-permission.index');

Route::get('/school-admin/{schoolAdminId}', [PermissionController::class, 'getSchoolAdminPermissions'])
    ->middleware(AdminCan::only(AdminAccessPermissions::VIEW))
    ->name('school-admins.permissions.index');

Route::get('/school-admin/{schoolAdminId}/effective', [PermissionController::class, 'getEffectivePermissions'])
    ->middleware(AdminCan::only(AdminAccessPermissions::VIEW))
    ->name('school-admins.permissions.effective');

Route::post('/school-admin/{schoolAdminId}', [PermissionController::class, 'givePermissionToSchoolAdmin'])
    ->middleware(AdminCan::only(AdminAccessPermissions::MANAGE_PERMISSIONS))
    ->name('school-admins.permissions.store');

Route::delete('/school-admin/{schoolAdminId}', [PermissionController::class, 'revokePermission'])
    ->middleware(AdminCan::only(AdminAccessPermissions::MANAGE_PERMISSIONS))
    ->name('school-admins.permissions.destroy');

// For clients that cannot send a body with DELETE.
Route::post('/school-admin/{schoolAdminId}/revoke', [PermissionController::class, 'revokePermission'])
    ->middleware(AdminCan::only(AdminAccessPermissions::MANAGE_PERMISSIONS))
    ->name('school-admins.permissions.revoke');
