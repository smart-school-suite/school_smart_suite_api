<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Hall\HallPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Hall\SpecialtyHallController;


Route::post("/assign", [SpecialtyHallController::class, "assignHallToSpecialty"])->name("assign.Hall")->middleware(AdminCan::of(HallPermissions::UPDATE));
Route::get("/hall-unassigned/{specialtyId}", [SpecialtyHallController::class, "getAssignableHalls"])->name("assignableHalls")->middleware(AdminCan::of(HallPermissions::VIEW));
Route::get("/hall-assigned/{specialtyId}", [SpecialtyHallController::class, "getAssignedHalls"])->name("assignedHalls")->middleware(AdminCan::of(HallPermissions::VIEW));
Route::delete("/delete/{specialtyId}", [SpecialtyHallController::class, "removeAllAssignedHalls"])->name("removeAll.AssignedHalls")->middleware(AdminCan::of(HallPermissions::UPDATE));
Route::post("/remove/assigned", [SpecialtyHallController::class, 'removeAssignedHalls'])->name("remove.assignedHall")->middleware(AdminCan::of(HallPermissions::UPDATE));
Route::get("/specialties", [SpecialtyHallController::class, 'getSpecialties'])->name("get.specialties")->middleware(AdminCan::of(HallPermissions::VIEW));
Route::post("/import", [SpecialtyHallController::class, "importSpecialtyHalls"])->name("import.specialtyHall")->middleware(AdminCan::of(HallPermissions::UPDATE));
