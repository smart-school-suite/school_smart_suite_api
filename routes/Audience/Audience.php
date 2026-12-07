<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Announcement\AnnouncementPermissions;
use App\Constant\Authorization\Permissions\SchoolEvent\SchoolEventPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Audience\AudienceController;


Route::get("/summary", [AudienceController::class, 'getSchoolAudienceSummary'])->name("audience.summary")->middleware(AdminCan::of(AnnouncementPermissions::VIEW, SchoolEventPermissions::VIEW));
Route::get("/school-admin", [AudienceController::class, 'getSchoolAdminAudience'])->name("schoolAdmin.audience")->middleware(AdminCan::of(AnnouncementPermissions::VIEW, SchoolEventPermissions::VIEW));
Route::get("/teacher/level", [AudienceController::class, 'getTeacherAudienceByLevel'])->name("teacher.level.audience")->middleware(AdminCan::of(AnnouncementPermissions::VIEW, SchoolEventPermissions::VIEW));
Route::get("/teacher/specialty", [AudienceController::class, 'getTeacherAudienceBySpecialty'])->name("teacher.specialty.audience")->middleware(AdminCan::of(AnnouncementPermissions::VIEW, SchoolEventPermissions::VIEW));
Route::get("/teacher/department", [AudienceController::class, 'getTeacherAudienceByDepartment'])->name("teacher.department.audience")->middleware(AdminCan::of(AnnouncementPermissions::VIEW, SchoolEventPermissions::VIEW));
Route::get("/student", [AudienceController::class, 'getStudentAudience'])->name("student.audience")->middleware(AdminCan::of(AnnouncementPermissions::VIEW, SchoolEventPermissions::VIEW));
Route::get("/student/department", [AudienceController::class, 'getStudentAudienceByDepartment'])->name("student.department.audience")->middleware(AdminCan::of(AnnouncementPermissions::VIEW, SchoolEventPermissions::VIEW));
Route::get("/student/level", [AudienceController::class, 'getStudentAudienceByLevel'])->name("student.level.audience")->middleware(AdminCan::of(AnnouncementPermissions::VIEW, SchoolEventPermissions::VIEW));
Route::get("/student/specialty", [AudienceController::class, 'getStudentAudienceBySpecialty'])->name("student.specialty.audience")->middleware(AdminCan::of(AnnouncementPermissions::VIEW, SchoolEventPermissions::VIEW));
Route::get("/teacher", [AudienceController::class, "getTeacherAudience"])->name("teacher.audience")->middleware(AdminCan::of(AnnouncementPermissions::VIEW, SchoolEventPermissions::VIEW));
