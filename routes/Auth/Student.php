<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Student\StudentPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\Student\LoginStudentController;
use App\Http\Controllers\Auth\Student\LogoutStudentController;
use App\Http\Controllers\Auth\Student\CreateStudentController;
use App\Http\Controllers\Auth\Student\GetAuthStudentController;
use App\Http\Controllers\Auth\Student\ChangePasswordController;
use App\Http\Controllers\Auth\Student\ResetPasswordController;
use App\Http\Controllers\Auth\Student\ValidateOtpController;
use App\Http\Middleware\IdentifyTenant;

// Login
Route::post('/login', [LoginStudentController::class, 'loginStudent'])
    ->name('student.login')
    ->middleware(AdminCan::anyone());

// OTP Verification (for login)
Route::post('/verify-otp', [ValidateOtpController::class, 'verifyOtp'])
    ->name('student.otp.verify')
    ->middleware(AdminCan::anyone());

// Request New OTP (for login)
Route::post('/request-otp', [ValidateOtpController::class, 'requestNewOtp'])
    ->name('student.otp.resend')
    ->middleware(AdminCan::anyone());
Route::post('/resend-otp', [ValidateOtpController::class, 'requestNewOtp'])
    ->name('student.otp.resend.alias')
    ->middleware(AdminCan::anyone());

// Password Reset
Route::post('/password/reset', [ResetPasswordController::class, 'resetStudentPassword'])
    ->name('student.password.email')
    ->middleware(AdminCan::anyone());
Route::post('/password/reset/verify-otp', [ResetPasswordController::class, 'verifyStudentOtp'])
    ->name('student.password.verify')
    ->middleware(AdminCan::anyone());
Route::post('/password/reset/update', [ResetPasswordController::class, 'changeStudentPasswordUnAuthenticated'])
    ->name('student.password.update')
    ->middleware(AdminCan::anyone());

// Authenticated routes (requires sanctum and tenant identification)
Route::middleware(['auth:sanctum', IdentifyTenant::class])->group(function () {
    // Logout
    Route::post('/logout', [LogoutStudentController::class, 'logoutStudent'])
        ->name('student.logout')
        ->middleware(AdminCan::anyone());

    // Get authenticated student details
    Route::get('/me', [GetAuthStudentController::class, 'getAuthStudent'])
        ->name('student.me')
        ->middleware(AdminCan::anyone());

    // Change Password (authenticated)
    Route::post('/password/change', [ChangePasswordController::class, 'changeStudentPassword'])
        ->name('student.password.change')
        ->middleware(AdminCan::anyone());

    // Create new student (requires tenant identification and student limit)
    Route::post('/register', [CreateStudentController::class, 'createStudent'])
        ->name('student.register')
        ->middleware(AdminCan::of(StudentPermissions::CREATE));
});
