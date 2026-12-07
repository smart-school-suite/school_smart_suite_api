<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Specialty\SpecialtyPermissions;
use illuminate\Support\Facades\Route;
use App\Http\Controllers\Specialty\SpecialtyController;

Route::post('/', [SpecialtyController::class, 'createSpecialty'])
    ->name('specialties.store')
    ->middleware(AdminCan::of(SpecialtyPermissions::CREATE));

Route::get('/', [SpecialtyController::class, 'getSpecialtiesBySchoolBranch'])
    ->name('specialties.index')
    ->middleware(AdminCan::of(SpecialtyPermissions::VIEW));

Route::get('/specialty/level', [SpecialtyController::class, 'getSpecialtyLevels'])->name('specialty.level.get')->middleware(AdminCan::of(SpecialtyPermissions::VIEW));

Route::get('/{specialtyId}', [SpecialtyController::class, 'getSpecialtyDetails'])
    ->name('specialties.show')
    ->middleware(AdminCan::of(SpecialtyPermissions::VIEW));

Route::put('/{specialtyId}', [SpecialtyController::class, 'updateSpecialty'])
    ->name('specialties.update')
    ->middleware(AdminCan::of(SpecialtyPermissions::UPDATE));

Route::delete('/{specialtyId}', [SpecialtyController::class, 'deleteSpecialty'])
    ->name('specialties.destroy')
    ->middleware(AdminCan::of(SpecialtyPermissions::DELETE));

Route::post('/{specialtyId}/activate', [SpecialtyController::class, 'activateSpecialty'])
    ->name('specialties.activate')
    ->middleware(AdminCan::of(SpecialtyPermissions::UPDATE));

Route::post('/{specialtyId}/deactivate', [SpecialtyController::class, 'deactivateSpecialty'])
    ->name('specialties.deactivate')
    ->middleware(AdminCan::of(SpecialtyPermissions::UPDATE));

Route::post('/bulk-delete', [SpecialtyController::class, 'bulkDeleteSpecialty'])
    ->name('specialties.bulk-delete')
    ->middleware(AdminCan::of(SpecialtyPermissions::DELETE));

Route::patch('/bulk-update', [SpecialtyController::class, 'bulkUdateSpecialty'])
    ->name('specialties.bulk-update')
    ->middleware(AdminCan::of(SpecialtyPermissions::UPDATE));

Route::post('/bulk-activate', [SpecialtyController::class, 'bulkActivateSpecialty'])
    ->name('specialties.bulk-activate')
    ->middleware(AdminCan::of(SpecialtyPermissions::UPDATE));

Route::post('/bulk-deactivate', [SpecialtyController::class, 'bulkDeactivateSpecialty'])
    ->name('specialties.bulk-deactivate')
    ->middleware(AdminCan::of(SpecialtyPermissions::UPDATE));

Route::post('/import', [SpecialtyController::class, 'importSpecialty'])->name('import.specialty')->middleware(AdminCan::of(SpecialtyPermissions::CREATE));
