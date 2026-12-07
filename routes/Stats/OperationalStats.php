<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Analytics\AnalyticsPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Stats\OperationalStatController;

Route::get("/student/total", [OperationalStatController::class, "getStudentTotal"])->name("student.total")->middleware(AdminCan::of(AnalyticsPermissions::OPERATIONAL));
Route::get("/student/registration-source/{year}", [OperationalStatController::class, "getStudentRegistrationSource"])->name("student.registration.source")->middleware(AdminCan::of(AnalyticsPermissions::OPERATIONAL));
Route::get("/card-stats", [OperationalStatController::class,  "getCardStats"])->name("card.stats")->middleware(AdminCan::of(AnalyticsPermissions::OPERATIONAL));
Route::get("/student-dropout/rate/{year}", [OperationalStatController::class, "getStudentDropoutRate"])->name("student.dropout.rate")->middleware(AdminCan::of(AnalyticsPermissions::OPERATIONAL));
Route::get("/student-dropout/rate/level/{year}", [OperationalStatController::class, "getStudentLevelDropoutRate"])->name("student.dropout.rate.level")->middleware(AdminCan::of(AnalyticsPermissions::OPERATIONAL));
Route::get("/student-retention/rate/level/{year}", [OperationalStatController::class,"getStudentLevelRetentionRate"])->name("student.retention.rate.level")->middleware(AdminCan::of(AnalyticsPermissions::OPERATIONAL));
Route::get("/student-retention/rate", [OperationalStatController::class, "getStudentRetentionRate"])->name("student.retention.rate")->middleware(AdminCan::of(AnalyticsPermissions::OPERATIONAL));
Route::get("/teacher-student/ratio/level", [OperationalStatController::class, "getTeacherStudentRatiolLevel"])->name("teacher.student.ratio.level")->middleware(AdminCan::of(AnalyticsPermissions::OPERATIONAL));
Route::get("/teacher-student/ratio", [OperationalStatController::class, "getTeacherStudentRatio"])->name("teacher.student.ratio")->middleware(AdminCan::of(AnalyticsPermissions::OPERATIONAL));
Route::get("/student-registration/{year}", [OperationalStatController::class, "getStudentRegistration"])->name("student.registration")->middleware(AdminCan::of(AnalyticsPermissions::OPERATIONAL));
Route::get("/student-registration/level/{year}", [OperationalStatController::class, "getStudentLevelRegistration"])->name("student.registration.level")->middleware(AdminCan::of(AnalyticsPermissions::OPERATIONAL));
Route::get("/teacher-retention/rate", [OperationalStatController::class, "getTeacherRetentionRate"])->name("teacher.retention.rate")->middleware(AdminCan::of(AnalyticsPermissions::OPERATIONAL));
