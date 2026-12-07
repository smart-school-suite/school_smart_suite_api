<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\School\SchoolPermissions;
use App\Constant\Authorization\Permissions\Student\StudentPermissions;
use App\Constant\Authorization\Permissions\Teacher\TeacherPermissions;
use App\Http\Controllers\Asset\SchoolAdminAvatarController;
use App\Http\Controllers\Asset\SchoolLogoController;
use App\Http\Controllers\Asset\StudentAvatarController;
use App\Http\Controllers\Asset\TeacherAvatarController;
use Illuminate\Support\Facades\Route;

Route::post('/school-admin/upload', [SchoolAdminAvatarController::class, 'uploadAvatar'])->name('schoolAdmin.avatar.upload')->middleware(AdminCan::anyone());
Route::delete('/school-admin/remove', [SchoolAdminAvatarController::class, 'removeAvatar'])->name('schoolAdmin.avatar.remove')->middleware(AdminCan::anyone());

Route::post('/school-logo/upload', [SchoolLogoController::class, 'uploadLogo'])->name('school.logo.upload')->middleware(AdminCan::of(SchoolPermissions::UPDATE));
Route::delete('/school-logo/remove', [SchoolLogoController::class, 'removeLogo'])->name('school.logo.remove')->middleware(AdminCan::of(SchoolPermissions::UPDATE));

Route::post('/student-avatar/upload', [StudentAvatarController::class, 'uploadAvatar'])->name('student.avatar.upload')->middleware(AdminCan::of(StudentPermissions::UPDATE));
Route::delete('/student-avatar/remove', [StudentAvatarController::class, 'removeAvatar'])->name('student.avatar.remove')->middleware(AdminCan::of(StudentPermissions::UPDATE));

Route::post('/teacher-avatar/upload', [TeacherAvatarController::class, 'uploadAvatar'])->name('teacher.avatar.upload')->middleware(AdminCan::of(TeacherPermissions::UPDATE));
Route::delete('/teacher-avatar/remove', [TeacherAvatarController::class, 'removeAvatar'])->name('teacher.avatar.remove')->middleware(AdminCan::of(TeacherPermissions::UPDATE));
