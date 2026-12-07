<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Department\DepartmentPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Department\DepartmentController;

Route::post('/', [DepartmentController::class, 'createDepartment'])
    ->name('departments.store')
    ->middleware(AdminCan::of(DepartmentPermissions::CREATE));

Route::get('/', [DepartmentController::class, 'getDepartments'])
    ->name('departments.index')
    ->middleware(AdminCan::of(DepartmentPermissions::VIEW));

Route::get('/{departmentId}', [DepartmentController::class, 'getDepartmentDetails'])
    ->name('departments.show')
    ->middleware(AdminCan::of(DepartmentPermissions::VIEW));

Route::get('/my/departments', [DepartmentController::class, 'getDepartments'])
    ->name('my-departments.index')
    ->middleware(AdminCan::of(DepartmentPermissions::VIEW));

Route::put('/{departmentId}', [DepartmentController::class, 'updateDepartment'])
    ->name('departments.update')
    ->middleware(AdminCan::of(DepartmentPermissions::UPDATE));

Route::delete('/{departmentId}', [DepartmentController::class, 'deleteDepartment'])
    ->name('departments.destroy')
    ->middleware(AdminCan::of(DepartmentPermissions::DELETE));

Route::post('/{departmentId}/activate', [DepartmentController::class, 'activateDepartment'])
    ->name('departments.activate')
    ->middleware(AdminCan::of(DepartmentPermissions::UPDATE));

Route::post('/{departmentId}/deactivate', [DepartmentController::class, 'deactivateDepartment'])
    ->name('departments.deactivate')
    ->middleware(AdminCan::of(DepartmentPermissions::UPDATE));

Route::patch('/bulk-update', [DepartmentController::class, 'bulkUpdateDepartment'])
    ->name('departments.bulk-update')
    ->middleware(AdminCan::of(DepartmentPermissions::UPDATE));

Route::post('/bulk-delete', [DepartmentController::class, 'bulkDeleteDepartment'])
    ->name('departments.bulk-delete')
    ->middleware(AdminCan::of(DepartmentPermissions::DELETE));

Route::post('/bulk-activate', [DepartmentController::class, 'bulkActivateDepartment'])
    ->name('departments.bulk-activate')
    ->middleware(AdminCan::of(DepartmentPermissions::UPDATE));

Route::post('/bulk-deactivate', [DepartmentController::class, 'bulkDeactivateDepartment'])
    ->name('departments.bulk-deactivate')
    ->middleware(AdminCan::of(DepartmentPermissions::UPDATE));

Route::post('/import', [DepartmentController::class, 'importDepartment'])->name('departents.import')->middleware(AdminCan::of(DepartmentPermissions::CREATE));
