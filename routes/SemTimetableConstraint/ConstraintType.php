<?php

use App\Support\Authorization\AdminCan;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SemTimetableConstraint\ConstraintTypeController;

Route::get('/', [ConstraintTypeController::class, 'getConstraintTypes'])->name("getConstraintTypes")->middleware(AdminCan::anyone());
Route::get('/{constraintTypeId}', [ConstraintTypeController::class, 'getConstraintTypeById'])->name("getConstraintTypeById")->middleware(AdminCan::anyone());
Route::post('/{constraintTypeId}/activate', [ConstraintTypeController::class, 'activateConstraintType'])->name("activateConstraintType")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::post('/{constraintTypeId}/deactivate', [ConstraintTypeController::class, 'deactivateConstraintType'])->name("deactivateConstraintType")->middleware(['auth:sanctum', AdminCan::platform()]);
