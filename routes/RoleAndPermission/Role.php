<?php

use App\Constant\Authorization\Permissions\RBAC\AdminAccessPermissions;
use App\Constant\Authorization\Permissions\RBAC\RolePermissions;
use App\Http\Controllers\RBAC\RoleController;
use App\Support\Authorization\AdminCan;
use Illuminate\Support\Facades\Route;

// Administrators' roles
Route::get('/school-admins/{schoolAdminId}', [RoleController::class, 'getSchoolAdminRoles'])
    ->middleware(AdminCan::only(AdminAccessPermissions::VIEW))
    ->name('school-admins.roles.index');

Route::post('/school-admins/{schoolAdminId}', [RoleController::class, 'assignRoleSchoolAdmin'])
    ->middleware(AdminCan::only(AdminAccessPermissions::MANAGE_ROLES))
    ->name('school-admins.roles.store');

Route::delete('/school-admins/{schoolAdminId}', [RoleController::class, 'removeRoleSchoolAdmin'])
    ->middleware(AdminCan::only(AdminAccessPermissions::MANAGE_ROLES))
    ->name('school-admins.roles.destroy');

// For clients that cannot send a body with DELETE.
Route::post('/school-admins/{schoolAdminId}/remove', [RoleController::class, 'removeRoleSchoolAdmin'])
    ->middleware(AdminCan::only(AdminAccessPermissions::MANAGE_ROLES))
    ->name('school-admins.roles.remove');

Route::get('/audit-log', [RoleController::class, 'getAuditLog'])
    ->middleware(AdminCan::only(AdminAccessPermissions::VIEW))
    ->name('roles.audit-log');

// Roles
Route::get('/', [RoleController::class, 'getRoles'])
    ->middleware(AdminCan::only(RolePermissions::VIEW, AdminAccessPermissions::VIEW))
    ->name('roles.index');

Route::post('/', [RoleController::class, 'createRole'])
    ->middleware(AdminCan::only(RolePermissions::CREATE))
    ->name('roles.store');

Route::get('/{roleId}', [RoleController::class, 'getRoleDetails'])
    ->middleware(AdminCan::only(RolePermissions::VIEW, AdminAccessPermissions::VIEW))
    ->name('roles.show');

Route::put('/{roleId}', [RoleController::class, 'updateRole'])
    ->middleware(AdminCan::only(RolePermissions::UPDATE))
    ->name('roles.update');

Route::delete('/{roleId}', [RoleController::class, 'deleteRole'])
    ->middleware(AdminCan::only(RolePermissions::DELETE))
    ->name('roles.destroy');

// A role's permissions
Route::get('/{roleId}/permissions', [RoleController::class, 'getRolePermissions'])
    ->middleware(AdminCan::only(RolePermissions::VIEW, AdminAccessPermissions::VIEW))
    ->name('roles.permissions.index');

Route::put('/{roleId}/permissions', [RoleController::class, 'syncRolePermissions'])
    ->middleware(AdminCan::only(RolePermissions::UPDATE))
    ->name('roles.permissions.sync');

Route::post('/{roleId}/permissions', [RoleController::class, 'addRolePermissions'])
    ->middleware(AdminCan::only(RolePermissions::UPDATE))
    ->name('roles.permissions.store');

Route::delete('/{roleId}/permissions', [RoleController::class, 'removeRolePermissions'])
    ->middleware(AdminCan::only(RolePermissions::UPDATE))
    ->name('roles.permissions.destroy');

Route::post('/{roleId}/permissions/remove', [RoleController::class, 'removeRolePermissions'])
    ->middleware(AdminCan::only(RolePermissions::UPDATE))
    ->name('roles.permissions.remove');
