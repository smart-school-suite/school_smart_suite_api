<?php

use App\Support\Authorization\AdminCan;
use App\Http\Controllers\Hall\HallTypeController;
use Illuminate\Support\Facades\Route;

Route::post("/create", [HallTypeController::class, "createHallType"])->name("create.hallType")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::put("/update/{hallTypeId}", [HallTypeController::class, "updateHallType"])->name("update.hallType")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::delete("/delete/{hallTypeId}", [HallTypeController::class, "deleteHallType"])->name("delete.hallType")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::get("/active", [HallTypeController::class, "getActiveHallTypes"])->name("active.hallTypes")->middleware(AdminCan::anyone());
Route::get("/", [HallTypeController::class, "getAllHallTypes"])->name("hallTypes")->middleware(AdminCan::anyone());
Route::post("/deactivate/{hallTypeId}", [HallTypeController::class, "deactivateHallType"])->name("deactivate.hallType")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::post("/activate/{hallTypeId}", [HallTypeController::class, "activateHallType"])->name("activate.hallType")->middleware(['auth:sanctum', AdminCan::platform()]);
