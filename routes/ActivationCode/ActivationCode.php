<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\ActivationCode\ActivationCodePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ActivationCode\ActivationCodeController;

Route::post('/purchase', [ActivationCodeController::class, 'purchaseActivationCode'])->name("purchase.activationCode")->middleware(AdminCan::of(ActivationCodePermissions::PURCHASE));
Route::get('/school', [ActivationCodeController::class, 'getSchoolBranchActivationCodes'])->name("get.schoolBranchActivationCode")->middleware(AdminCan::of(ActivationCodePermissions::VIEW));
Route::post('/student/activate', [ActivationCodeController::class, 'activateStudentAccount'])->name("activate.studentAccount.activationCode")->middleware(AdminCan::of(ActivationCodePermissions::ASSIGN));
Route::post('/teacher/activate', [ActivationCodeController::class, 'activateTeacherAccount'])->name("activate.teacherAccount.activationCode")->middleware(AdminCan::of(ActivationCodePermissions::ASSIGN));
Route::get("/usage", [ActivationCodeController::class, "getActivationCodeUsage"])->name("activationCodeUsage.index")->middleware(AdminCan::of(ActivationCodePermissions::VIEW));
Route::get('/status/student', [ActivationCodeController::class,  "getStudentActivationCodeStatus"])->name("activationCodeStatus.Student")->middleware(AdminCan::of(ActivationCodePermissions::VIEW));
Route::get('/status/teacher', [ActivationCodeController::class,  "getTeacherActivationCodeStatus"])->name("activationCodeStatus.Teacher")->middleware(AdminCan::of(ActivationCodePermissions::VIEW));
Route::get('/student/subscription/{studentId}', [ActivationCodeController::class,  "getStudentSubscriptionDetail"])->name("student.subscription.detail")->middleware(AdminCan::of(ActivationCodePermissions::VIEW));
Route::get('/teacher/subscription/{teacherId}', [ActivationCodeController::class,  "getTeacherSubscriptionDetail"])->name("teacher.subscription.detail")->middleware(AdminCan::of(ActivationCodePermissions::VIEW));
