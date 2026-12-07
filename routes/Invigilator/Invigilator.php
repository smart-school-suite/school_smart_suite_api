<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Exam\ExamTimetablePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Invigilator\InvigilatorController;

Route::post("/assign", [InvigilatorController::class, "assignExamInvigilator"])->name("create.invigilator")->middleware(AdminCan::of(ExamTimetablePermissions::UPDATE));
Route::post("/remove", [InvigilatorController::class, "removeAssignedInvigilators"])->name("remove.invigilator")->middleware(AdminCan::of(ExamTimetablePermissions::UPDATE));
Route::get("exam/{examId}", [InvigilatorController::class, "getAssignedInvigilators"])->name("get.invigilators")->middleware(AdminCan::of(ExamTimetablePermissions::VIEW));
Route::get("exam/{examId}/potential", [InvigilatorController::class, "getPotentialInvigilators"])->name("get.potentialInvigilators")->middleware(AdminCan::of(ExamTimetablePermissions::VIEW));
