<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\SchoolAdmin\SchoolAdminPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\SchoolAdmin\UpdateSchoolAdminProfileController;
use App\Http\Controllers\SchoolAdmin\SchoolAdminController;


Route::get('/', [SchoolAdminController::class, 'getSchoolAdmin'])
    ->name('school-admins.index')
    ->middleware(AdminCan::only(SchoolAdminPermissions::VIEW));
Route::put('/update-profile', [UpdateSchoolAdminProfileController::class, "UpdateSchoolAdminProfile"])->name('school-admin.update-profile')->middleware(AdminCan::anyone());
Route::get('/username-availability', [UpdateSchoolAdminProfileController::class, 'checkUsernameAvailability'])->name('school-admin.username-availability')->middleware(AdminCan::anyone());

Route::get('/{schoolAdminId}', [SchoolAdminController::class, 'getSchoolAdminDetails'])
    ->name('school-admins.show')
    ->middleware(AdminCan::only(SchoolAdminPermissions::VIEW));

Route::put('/{schoolAdminId}', [SchoolAdminController::class, 'updateSchoolAdmin'])
    ->name('school-admins.update')
    ->middleware(AdminCan::only(SchoolAdminPermissions::UPDATE));

Route::delete('/{schoolAdminId}', [SchoolAdminController::class, 'deleteSchoolAdmin'])
    ->name('school-admins.destroy')
    ->middleware(AdminCan::only(SchoolAdminPermissions::DELETE));

Route::post('/{schoolAdminId}/deactivate', [SchoolAdminController::class, 'deactivateAccount'])
    ->name('school-admins.deactivate')
    ->middleware(AdminCan::only(SchoolAdminPermissions::UPDATE));

Route::post('/{schoolAdminId}/activate', [SchoolAdminController::class, 'activateAccount'])
    ->name('school-admins.activate')
    ->middleware(AdminCan::only(SchoolAdminPermissions::UPDATE));

Route::post('/bulk-delete', [SchoolAdminController::class, 'bulkDeleteSchoolAdmin'])
    ->name('school-admins.bulk-delete')
    ->middleware(AdminCan::only(SchoolAdminPermissions::DELETE));

Route::patch('/bulk-update', [SchoolAdminController::class, 'bulkUpdateSchoolAdmin'])
    ->name('school-admins.bulk-update')
    ->middleware(AdminCan::only(SchoolAdminPermissions::UPDATE));

Route::post('/bulk-deactivate', [SchoolAdminController::class, 'bulkDeactivateSchoolAdmin'])
    ->name('school-admins.bulk-deactivate')
    ->middleware(AdminCan::only(SchoolAdminPermissions::UPDATE));

Route::post('/bulk-activate', [SchoolAdminController::class, 'bulkActivateSchoolAdmin'])
    ->name('school-admins.bulk-activate')
    ->middleware(AdminCan::only(SchoolAdminPermissions::UPDATE));

Route::post("/import", [SchoolAdminController::class, "importSchoolAdmins"])->name("import.schooladmin")->middleware(AdminCan::only(SchoolAdminPermissions::CREATE));
