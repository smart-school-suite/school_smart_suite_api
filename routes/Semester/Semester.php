<?php

use App\Support\Authorization\AdminCan;
use illuminate\Support\Facades\Route;
use App\Http\Middleware\IdentifyTenant;
use App\Http\Controllers\Semester\SemesterController;

Route::post('/', [SemesterController::class, 'createSemester'])
->name('semesters.store')
->middleware(['auth:sanctum', AdminCan::platform()]);

Route::delete('/{semesterId}', [SemesterController::class, 'deleteSemester'])
->name('semesters.destroy')
->middleware(['auth:sanctum', AdminCan::platform()]);

Route::put('/{semesterId}', [SemesterController::class, 'updateSemester'])
->name('semesters.update')
->middleware(['auth:sanctum', AdminCan::platform()]);

Route::middleware(['auth:sanctum', IdentifyTenant::class])->get('/', [SemesterController::class, 'getSemesters'])
    ->name('semesters.index')
    ->middleware(AdminCan::anyone());
