<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\Student\LoginStudentController;
use App\Http\Controllers\Auth\Student\LogoutStudentController;
use App\Http\Controllers\Auth\Student\CreateStudentController;
use App\Http\Controllers\Auth\Student\GetAuthStudentController;
use App\Http\Controllers\Auth\Student\ChangePasswordController;
use App\Http\Controllers\Auth\Student\ResetPasswordController;
use App\Http\Controllers\Auth\Student\ValidateOtpController;
use App\Http\Controllers\Auth\Student\UpdateStudentProfileController;
use App\Http\Controllers\Auth\Student\StudentSubscriptionController;
use App\Http\Middleware\IdentifyTenant;
use App\Http\Middleware\SchoolAdminAccountControl\CheckSchoolAdminAccountStatus;
use App\Http\Middleware\StudentAccountControl\CheckStudentAccountStatus;

// Login
Route::post('/login', [LoginStudentController::class, 'loginStudent'])
    ->name('student.login');

// OTP Verification (for login)
Route::post('/verify-otp', [ValidateOtpController::class, 'verifyOtp'])
    ->name('student.otp.verify');

// Request New OTP (for login)
Route::post('/request-otp', [ValidateOtpController::class, 'requestNewOtp'])
    ->name('student.otp.resend');
Route::post('/resend-otp', [ValidateOtpController::class, 'requestNewOtp'])
    ->name('student.otp.resend.alias');

// Password Reset
Route::post('/password/reset', [ResetPasswordController::class, 'resetStudentPassword'])
    ->name('student.password.email');
Route::post('/password/reset/verify-otp', [ResetPasswordController::class, 'verifyStudentOtp'])
    ->name('student.password.verify');
Route::post('/password/reset/update', [ResetPasswordController::class, 'changeStudentPasswordUnAuthenticated'])
    ->name('student.password.update');

// Authenticated student routes
Route::middleware(['auth:sanctum', IdentifyTenant::class])->group(function () {
    // Logout stays open to any token so a blocked student can still sign out.
    Route::post('/logout', [LogoutStudentController::class, 'logoutStudent'])
        ->name('student.logout');

    // Like the school admin routes: only an active student's token is accepted,
    // so a deactivated or dropped-out student is locked out right away.
    Route::middleware([CheckStudentAccountStatus::class])->group(function () {
        Route::get('/me', [GetAuthStudentController::class, 'getAuthStudent'])
            ->name('student.me');

        // The student's account activation, shown in the app's settings.
        Route::get('/subscription', [StudentSubscriptionController::class, 'show'])
            ->name('student.subscription');

        Route::post('/password/change', [ChangePasswordController::class, 'changeStudentPassword'])
            ->name('student.password.change');

        // Only the fields in UpdateStudentProfileService::EDITABLE.
        Route::patch('/profile', [UpdateStudentProfileController::class, 'update'])
            ->middleware('throttle:20,1')
            ->name('student.profile.update');
    });

    // Creating a student is a school admin action (the desktop app), never a student's.
    Route::post('/register', [CreateStudentController::class, 'createStudent'])
        ->middleware([CheckSchoolAdminAccountStatus::class])
        ->name('student.register');
});
