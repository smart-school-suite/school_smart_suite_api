<?php

use App\Support\Authorization\AdminCan;
use App\Http\Controllers\Student\StudentParentRelationshipController;
use Illuminate\Support\Facades\Route;

Route::get("/active", [StudentParentRelationshipController::class, 'getActiveStudentParentRelationships'])->name("active.studentParentRelationship")->middleware(AdminCan::anyone());
Route::get("/", [StudentParentRelationshipController::class, 'getAllStudentParentRelationship'])->name("studentParentRelationship")->middleware(AdminCan::anyone());
