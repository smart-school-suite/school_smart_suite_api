<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\GradeScale\GradeScalePermissions;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\GradeScale\SchoolGradeScaleController;

Route::get('/categories', [SchoolGradeScaleController::class, "getGradeScaleCategories"])
    ->name("grade-scale.categories")
    ->middleware(AdminCan::of(GradeScalePermissions::VIEW));

Route::get('/category/{categoryId}/configType/{configType}/maxScore/{maxScore}', [SchoolGradeScaleController::class, 'getGradeScaleCategoryById'])
    ->name('grade-scale.category')
    ->middleware(AdminCan::of(GradeScalePermissions::VIEW));

Route::post('/bulk-delete', [SchoolGradeScaleController::class, 'bulkDeleteGradeScale'])
    ->name('grade-scale.bulk-delete')
    ->middleware(AdminCan::of(GradeScalePermissions::DELETE));

Route::delete('/{categoryId}', [SchoolGradeScaleController::class, 'deleteGradeScale'])
    ->name('grade-scale.delete')
    ->middleware(AdminCan::of(GradeScalePermissions::DELETE));

Route::post('/bulk-copy', [SchoolGradeScaleController::class, 'bulkCopyGradeScale'])
    ->name('grade-scale.bulk-copy')
    ->middleware(AdminCan::of(GradeScalePermissions::CREATE));

Route::post('/import', [SchoolGradeScaleController::class, 'importGradeScale'])
    ->name('grade-scale.import')
    ->middleware(AdminCan::of(GradeScalePermissions::CREATE));

Route::patch('/update', [SchoolGradeScaleController::class, 'updateGradeScale'])
    ->name('grade-scale.update')
    ->middleware(AdminCan::of(GradeScalePermissions::UPDATE));

Route::post('category/activate/{categoryId}', [SchoolGradeScaleController::class, 'activateGradeScale'])
    ->name('grade-scale.activate')
    ->middleware(AdminCan::of(GradeScalePermissions::UPDATE));

Route::post('category/deactivate/{categoryId}', [SchoolGradeScaleController::class, 'deactivateGradeScale'])
    ->name('grade-scale.deactivate')
    ->middleware(AdminCan::of(GradeScalePermissions::UPDATE));

Route::get('categories/active', [SchoolGradeScaleController::class, 'getActiveGradeScaleCategory'])
    ->name('grade-scale.active')
    ->middleware(AdminCan::of(GradeScalePermissions::VIEW));

Route::get('category/details/{categoryId}', [SchoolGradeScaleController::class, 'getGradeScaleDetails'])
    ->name('grade-scale.details')
    ->middleware(AdminCan::of(GradeScalePermissions::VIEW));

Route::post('/create', [SchoolGradeScaleController::class, 'createGradeScale'])
    ->name('grade-scale.create')
    ->middleware(AdminCan::of(GradeScalePermissions::CREATE));

Route::post('category/bulk-activate', [SchoolGradeScaleController::class, 'bulkActivateGradeScale'])
   ->name('grade-scale-category.bulk-activate')
   ->middleware(AdminCan::of(GradeScalePermissions::UPDATE));

Route::post('category/bulk-deactivate', [SchoolGradeScaleController::class, 'bulkDeactivateGradeScale'])
   ->name('grade-scale-category.bulk-deactivate')
   ->middleware(AdminCan::of(GradeScalePermissions::UPDATE));

Route::post('/copy/source-category/{sourceCategoryId}/target-category/{targetCategoryId}', [SchoolGradeScaleController::class, 'copyGradeScaleCategory'])
    ->name('grade-scale.copy')
    ->middleware(AdminCan::of(GradeScalePermissions::CREATE));
