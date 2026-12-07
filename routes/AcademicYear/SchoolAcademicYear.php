<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\AcademicYear\AcademicYearPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AcademicYear\SchoolAcademicYearController;

Route::post('/create', [SchoolAcademicYearController::class, 'createSchoolAcademicYear'])->name('schoolAcademicYear.create')->middleware(AdminCan::of(AcademicYearPermissions::CREATE));
Route::get('/creation-options', [SchoolAcademicYearController::class, 'getCreationOptions'])->name('schoolAcademicYear.creationOptions')->middleware(AdminCan::of(AcademicYearPermissions::VIEW));
Route::put('/{schoolAcademicYearId}/update', [SchoolAcademicYearController::class, 'updateSchoolAcademicYear'])->name('schoolAcademicYear.update')->middleware(AdminCan::of(AcademicYearPermissions::UPDATE));
Route::get('/{schoolAcademicYearId}/update-rules', [SchoolAcademicYearController::class, 'getUpdateRules'])->name('schoolAcademicYear.updateRules')->middleware(AdminCan::of(AcademicYearPermissions::VIEW));
Route::get('/', [SchoolAcademicYearController::class, 'getSchoolAcademicYears'])->name('schoolAcademicYear.getAll')->middleware(AdminCan::of(AcademicYearPermissions::VIEW));
Route::get('/{schoolAcademicYearId}', [SchoolAcademicYearController::class, 'getSchoolAcademicYearById'])->name('schoolAcademicYear.getById')->middleware(AdminCan::of(AcademicYearPermissions::VIEW));
Route::delete('/{schoolAcademicYearId}/delete', [SchoolAcademicYearController::class, 'deleteSchoolAcademicYear'])->name('schoolAcademicYear.delete')->middleware(AdminCan::of(AcademicYearPermissions::DELETE));