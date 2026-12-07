<?php

use App\Support\Authorization\AdminCan;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Student\StudentSourceController;

Route::post("/create", [StudentSourceController::class, "createStudentSource"])->name("create.StudentSource")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::post("{studentSourceId}/update", [StudentSourceController::class, "updateStudentSource"])->name("update.StudentSource")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::delete("{studentSourceId}/delete", [StudentSourceController::class, "deleteStudentSource"])->name("delete.StudentSource")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::post("{studentSourceId}/activate", [StudentSourceController::class, "activateStudentSource"])->name("activate.StudentSource")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::post("{studentSourceId}/deactivate", [StudentSourceController::class, "deactivateStudentSource"])->name("deactivate.StudentSource")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::get("/active", [StudentSourceController::class, "getActiveStudentSource"])->name("get.active.StudentSource")->middleware(AdminCan::anyone());
Route::get("{studentSourceId}/details", [StudentSourceController::class, "getStudentSourceDetails"])->name("get.StudentSource.details")->middleware(AdminCan::anyone());
Route::get("/", [StudentSourceController::class, "getAllStudentSource"])->name("get.StudentSource")->middleware(AdminCan::anyone());
