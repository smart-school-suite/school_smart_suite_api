<?php

use App\Support\Authorization\AdminCan;
use App\Http\Controllers\Course\CourseTypeController;
use Illuminate\Support\Facades\Route;

Route::post("/create", [CourseTypeController::class, "createCourseType"])->name("create.CourseType")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::put("/update/{courseTypeId}", [CourseTypeController::class, "updateCourseType"])->name("update.CourseType")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::delete("/delete/{courseTypeId}", [CourseTypeController::class, "deleteCourseType"])->name("delete.CourseType")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::get("/active", [CourseTypeController::class, "getActiveCourseTypes"])->name("active.CourseTypes")->middleware(AdminCan::anyone());
Route::get("/", [CourseTypeController::class, "getAllCourseTypes"])->name("CourseTypes")->middleware(AdminCan::anyone());
Route::post("/deactivate/{courseTypeId}", [CourseTypeController::class, "deactivateCourseType"])->name("deactivate.CourseType")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::post("/activate/{courseTypeId}", [CourseTypeController::class, "activateCourseType"])->name("activate.CourseType")->middleware(['auth:sanctum', AdminCan::platform()]);
