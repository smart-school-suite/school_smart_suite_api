<?php

use App\Support\Authorization\AdminCan;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\GradeScale\GradeScaleCategoryController;

Route::post('/', [GradeScaleCategoryController::class, 'createCategory'])
    ->name('grade-categories.store')
    ->middleware(['auth:sanctum', AdminCan::platform()]);

Route::delete('/{categoryId}', [GradeScaleCategoryController::class, 'deleteCategory'])
    ->name('grade-categories.destroy')
    ->middleware(['auth:sanctum', AdminCan::platform()]);

Route::put('/{categoryId}', [GradeScaleCategoryController::class, 'updateCategory'])
    ->name('grade-categories.update')
    ->middleware(['auth:sanctum', AdminCan::platform()]);

Route::get('/', [GradeScaleCategoryController::class, 'getGradesCategory'])
    ->name('grade-categories.index')
    ->middleware(AdminCan::anyone());
