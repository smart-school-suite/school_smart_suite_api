<?php

use App\Support\Authorization\AdminCan;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AcademicYear\SystemAcademicYearController;

Route::get('/all', [SystemAcademicYearController::class, 'getAllSystemAcademicYears'])->name('systemAcademicYear.getAll')->middleware(AdminCan::anyone());
Route::get('/current-year', [SystemAcademicYearController::class, 'getSystemAcademicYearByCurrentYear'])->name('systemAcademicYear.getByCurrentYear')->middleware(AdminCan::anyone());
