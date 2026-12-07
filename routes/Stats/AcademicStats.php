<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Analytics\AnalyticsPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Stats\AcademicStatController;

Route::get("/card-stats/{year}", [AcademicStatController::class, "getCardStats"])->name("academic.card.stats")->middleware(AdminCan::of(AnalyticsPermissions::ACADEMIC));
Route::get("/exam-type/fail-rate/{year}", [AcademicStatController::class, "getExamTypeFailRate"])->name("exam.type.fail.rate")->middleware(AdminCan::of(AnalyticsPermissions::ACADEMIC));
Route::get("/level/fail-rate/{year}", [AcademicStatController::class, "getLevelFailRate"])->name("level.fail.rate")->middleware(AdminCan::of(AnalyticsPermissions::ACADEMIC));
Route::get("/school/fail-rate/{year}", [AcademicStatController::class, "getSchoolFailRate"])->name("school.fail.rate")->middleware(AdminCan::of(AnalyticsPermissions::ACADEMIC));
Route::get("/exam-type/average-gpa/{year}", [AcademicStatController::class, "getExamTypeAverageGpa"])->name("exam.type.average.gpa")->middleware(AdminCan::of(AnalyticsPermissions::ACADEMIC));
Route::get("/level/average-gpa/{year}", [AcademicStatController::class, "getLevelAverageGpa"])->name("level.average.gpa")->middleware(AdminCan::of(AnalyticsPermissions::ACADEMIC));
Route::get("/school/average-gpa/{year}", [AcademicStatController::class, "getSchoolAverageGpa"])->name("school.average.gpa")->middleware(AdminCan::of(AnalyticsPermissions::ACADEMIC));
Route::get("/exam-type/grade-distribution/{year}", [AcademicStatController::class, "getExamTypeGradeDistribution"])->name("exam.type.grade.distribution")->middleware(AdminCan::of(AnalyticsPermissions::ACADEMIC));
Route::get("/level/grade-distribution/{year}", [AcademicStatController::class, "getLevelGradeDistribution"])->name("level.grade.distribution")->middleware(AdminCan::of(AnalyticsPermissions::ACADEMIC));
Route::get("/school/grade-distribution/{year}", [AcademicStatController::class, "getSchoolGradeDistribution"])->name("school.grade.distribution")->middleware(AdminCan::of(AnalyticsPermissions::ACADEMIC));
Route::get("/exam-type/pass-rate/{year}", [AcademicStatController::class, "getExamTypePassRate"])->name("exam.type.pass.rate")->middleware(AdminCan::of(AnalyticsPermissions::ACADEMIC));
Route::get("/level/pass-rate/{year}", [AcademicStatController::class, "getLevelPassRate"])->name("level.pass.rate")->middleware(AdminCan::of(AnalyticsPermissions::ACADEMIC));
Route::get("/school/pass-rate/{year}", [AcademicStatController::class, "getSchoolPassRate"])->name("school.pass.rate")->middleware(AdminCan::of(AnalyticsPermissions::ACADEMIC));
Route::get("/exam-type/resit-total/{year}", [AcademicStatController::class, "getExamTypeResit"])->name("exam.type.resit.total")->middleware(AdminCan::of(AnalyticsPermissions::ACADEMIC));
Route::get("/level/resit-total/{year}", [AcademicStatController::class, "getResitLevelTotal"])->name("level.resit.total")->middleware(AdminCan::of(AnalyticsPermissions::ACADEMIC));
Route::get("/resit/success-rate/{year}", [AcademicStatController::class, "getResitSuccessRate"])->name("resit.success.rate")->middleware(AdminCan::of(AnalyticsPermissions::ACADEMIC));
Route::get("/school/resit-total/{year}", [AcademicStatController::class, "getSchoolResitTotal"])->name("school.resit.total")->middleware(AdminCan::of(AnalyticsPermissions::ACADEMIC));
