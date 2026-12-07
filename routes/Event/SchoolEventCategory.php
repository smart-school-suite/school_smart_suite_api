<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\SchoolEvent\SchoolEventCategoryPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SchoolEvent\SchoolEventCategoryController;

Route::post("/create", [SchoolEventCategoryController::class, 'createSchoolEventCategory'])->name("event-category.create")->middleware(AdminCan::of(SchoolEventCategoryPermissions::CREATE));
Route::put("/update/{eventCategoryId}", [SchoolEventCategoryController::class, 'updateSchoolEventCagory'])->name("event-category.update")->middleware(AdminCan::of(SchoolEventCategoryPermissions::UPDATE));
Route::delete("/delete/{eventCategoryId}", [SchoolEventCategoryController::class, 'deleteSchoolEventCategory'])->name("event-category.delete")->middleware(AdminCan::of(SchoolEventCategoryPermissions::DELETE));
Route::get("/", [SchoolEventCategoryController::class, 'getSchoolEventCategory'])->name("event-category.index")->middleware(AdminCan::of(SchoolEventCategoryPermissions::VIEW));
Route::post("/deactivate/{eventCategoryId}", [SchoolEventCategoryController::class, 'deactivateSchoolEventCategory'])->name("event-category.deactivate")->middleware(AdminCan::of(SchoolEventCategoryPermissions::UPDATE));
Route::post("/activate/{eventCategoryId}", [SchoolEventCategoryController::class, 'activateSchoolEventCategory'])->name("event-category.activate")->middleware(AdminCan::of(SchoolEventCategoryPermissions::UPDATE));
Route::get("/active", [SchoolEventCategoryController::class, 'getActiveSchoolEventCategory'])->name("get.active.event.category")->middleware(AdminCan::of(SchoolEventCategoryPermissions::VIEW));
Route::get("/details/{eventCategoryId}", [SchoolEventCategoryController::class, 'getSchoolEventCategoryDetails'])->name("get.school.event.category.details")->middleware(AdminCan::of(SchoolEventCategoryPermissions::VIEW));
