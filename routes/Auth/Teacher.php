<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Teacher\TeacherPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\Teacher\ChangePasswordController;
use App\Http\Controllers\Auth\Teacher\LoginTeacherController;
use App\Http\Controllers\Auth\Teacher\LogoutTeacherController;
use App\Http\Controllers\Auth\Teacher\GetAuthTeacherController;
use App\Http\Controllers\Auth\Teacher\ResetPasswordController;
use App\Http\Controllers\Auth\Teacher\ValidateOtpController;
use App\Http\Controllers\Auth\Teacher\CreateTeacherController;
use App\Http\Middleware\IdentifyTenant;
use App\Http\Middleware\LimitTeachers;

// Login
Route::post('/login', [LoginTeacherController::class, 'loginInstructor'])
    ->name('teacher.login')
    ->middleware(AdminCan::anyone());

// OTP Verification (for login)
Route::post('/verify-otp', [ValidateOtpController::class, 'verifyInstructorLoginOtp'])
    ->name('teacher.otp.verify')
    ->middleware(AdminCan::anyone());

// Request New OTP (for login)
Route::post('/request-otp', [ValidateOtpController::class, 'requestNewOtp'])
    ->name('teacher.otp.resend')
    ->middleware(AdminCan::anyone());

// Password Reset
Route::post('/password/reset', [ResetPasswordController::class, 'resetInstructorPassword'])
    ->name('teacher.password.email')
    ->middleware(AdminCan::anyone());
Route::post('/password/reset/verify-otp', [ResetPasswordController::class, 'verifyInstructorOtp'])
    ->name('teacher.password.verify')
    ->middleware(AdminCan::anyone());
Route::post('/password/reset/update', [ResetPasswordController::class, 'ChangeInstructorPasswordUnAuthenticated'])
    ->name('teacher.password.update')
    ->middleware(AdminCan::anyone());

// Authenticated routes (requires sanctum and tenant identification)
Route::middleware(['auth:sanctum', IdentifyTenant::class])->group(function () {
    // Logout
    Route::post('/logout', [LogoutTeacherController::class, 'logoutInstructor'])
        ->name('teacher.logout')
        ->middleware(AdminCan::anyone());

    // Get authenticated teacher details
    Route::get('/me', [GetAuthTeacherController::class, 'getAuthTeacher'])
        ->name('teacher.me')
        ->middleware(AdminCan::anyone());

    // Change Password (authenticated)
    Route::post('/password/change', [ChangePasswordController::class, 'changeInstructorPassword'])
        ->name('teacher.password.change')
        ->middleware(AdminCan::anyone());

    // Create new teacher (requires tenant identification and teacher limit)
    Route::post('/register', [CreateTeacherController::class, 'createInstructor'])
        ->name('teacher.register')
        ->middleware(AdminCan::of(TeacherPermissions::CREATE));
});
