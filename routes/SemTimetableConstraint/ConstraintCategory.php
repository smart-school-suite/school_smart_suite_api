<?php

use App\Support\Authorization\AdminCan;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SemTimetableConstraint\ConstraintCategoryController;

Route::get('/', [ConstraintCategoryController::class, 'getConstraintCategories'])->name("getConstraintCategories")->middleware(AdminCan::anyone());
Route::get('/{constraintCategoryId}', [ConstraintCategoryController::class, 'getConstraintCategoryById'])->name("getConstraintCategoryById")->middleware(AdminCan::anyone());
Route::post('/{constraintCategoryId}/activate', [ConstraintCategoryController::class, 'activateConstraintCategory'])->name("activateConstraintCategory")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::post('/{constraintCategoryId}/deactivate', [ConstraintCategoryController::class, 'deactivateConstraintCategory'])->name("deactivateConstraintCategory")->middleware(['auth:sanctum', AdminCan::platform()]);
