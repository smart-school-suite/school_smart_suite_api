<?php

use App\Support\Authorization\AdminCan;
use App\Http\Controllers\Gender\GenderController;
use Illuminate\Support\Facades\Route;

Route::post("/create", [GenderController::class, "createGender"])->name("create.gender")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::delete("/{genderId}/delete", [GenderController::class, "deleteGender"])->name("delete.gender")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::put("/{genderId}/update", [GenderController::class, "updateGender"])->name("update.gender")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::post("/{genderId}/activate", [GenderController::class, "activateGender"])->name("active.gender")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::get("/", [GenderController::class, "getAllGender"])->name("get.gender")->middleware(AdminCan::anyone());
Route::get("/active", [GenderController::class, "getActiveGender"])->name("get.active.gender")->middleware(AdminCan::anyone());
Route::post("/{genderId}/deactivate", [GenderController::class, "deactivateGender"])->name("deactivate.gender")->middleware(['auth:sanctum', AdminCan::platform()]);
