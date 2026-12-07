<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Graduation\GraduationPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Graduation\AlumniController;

Route::get("/", [AlumniController::class, 'getAlumni'])->name("get.alumni")->middleware(AdminCan::of(GraduationPermissions::VIEW));
Route::post("/{alumusId}/reinstate", [AlumniController::class, 'reinstateAlumus'])->name("reinstate.alumnus")->middleware(AdminCan::of(GraduationPermissions::MANAGE));
Route::get("/{alumusId}/details", [AlumniController::class, 'getAlumusDetails'])->name("get.alumusDetails")->middleware(AdminCan::of(GraduationPermissions::VIEW));
