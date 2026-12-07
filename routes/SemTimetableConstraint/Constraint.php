<?php

use App\Support\Authorization\AdminCan;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SemTimetableConstraint\ConstraintController;

Route::get('/category', [ConstraintController::class, 'getConstraintsByCategory'])->name("getConstraintsByCategory")->middleware(AdminCan::anyone());
Route::get('/all', [ConstraintController::class, 'getAllConstraints'])->name("getAllConstraints")->middleware(AdminCan::anyone());
Route::get('/{constraintId}', [ConstraintController::class, 'getConstraintById'])->name("getConstraintById")->middleware(AdminCan::anyone());
