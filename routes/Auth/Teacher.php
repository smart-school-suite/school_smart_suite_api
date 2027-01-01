<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\Teacher\LoginTeacherController;
use App\Http\Controllers\Auth\Teacher\LogoutTeacherController;
use App\Http\Controllers\Auth\Teacher\CreateTeacherController;
use App\Http\Controllers\Auth\Teacher\GetAuthTeacherController;
use App\Http\Controllers\Auth\Teacher\ChangePasswordController;
use App\Http\Controllers\Auth\Teacher\ResetPasswordController;
use App\Http\Controllers\Auth\Teacher\UpdateTeacherProfileController;
use App\Http\Controllers\Auth\Teacher\ValidateOtpController;
use App\Http\Controllers\Auth\Teacher\TeacherSubscriptionController;
use App\Http\Middleware\IdentifyTenant;
use App\Http\Middleware\SchoolAdminAccountControl\CheckSchoolAdminAccountStatus;
use App\Http\Middleware\TeacherAccountControl\CheckTeacherAccountStatus;

// Login
Route::post('/login', [LoginTeacherController::class, 'loginTeacher'])
    ->name('teacher.login');

// OTP Verification (for login)
Route::post('/verify-otp', [ValidateOtpController::class, 'verifyOtp'])
    ->name('teacher.otp.verify');

// Request New OTP (for login)
Route::post('/request-otp', [ValidateOtpController::class, 'requestNewOtp'])
    ->name('teacher.otp.resend');
Route::post('/resend-otp', [ValidateOtpController::class, 'requestNewOtp'])
    ->name('teacher.otp.resend.alias');

// Password Reset
Route::post('/password/reset', [ResetPasswordController::class, 'resetTeacherPassword'])
    ->name('teacher.password.email');
Route::post('/password/reset/verify-otp', [ResetPasswordController::class, 'verifyTeacherOtp'])
    ->name('teacher.password.verify');
Route::post('/password/reset/update', [ResetPasswordController::class, 'changeTeacherPasswordUnAuthenticated'])
    ->name('teacher.password.update');

// Authenticated teacher routes
Route::middleware(['auth:sanctum', IdentifyTenant::class])->group(function () {
    // Logout stays open to any token so a blocked teacher can still sign out.
    Route::post('/logout', [LogoutTeacherController::class, 'logoutTeacher'])
        ->name('teacher.logout');

    // Like the school admin routes: only an active teacher's token is accepted,
    // so a deactivated teacher is locked out right away.
    Route::middleware([CheckTeacherAccountStatus::class])->group(function () {
        Route::get('/me', [GetAuthTeacherController::class, 'getAuthTeacher'])
            ->name('teacher.me');

        // The branches the teacher works in; X-School-Branch chooses one of them.
        Route::get('/branches', [GetAuthTeacherController::class, 'getBranches'])
            ->name('teacher.branches');

        // What each of those branches records about the teacher.
        Route::get('/schools', [GetAuthTeacherController::class, 'getSchools'])
            ->name('teacher.schools');

        // The teacher's account activation, shown in the app's settings.
        Route::get('/subscription', [TeacherSubscriptionController::class, 'show'])
            ->name('teacher.subscription');

        Route::post('/password/change', [ChangePasswordController::class, 'changeTeacherPassword'])
            ->name('teacher.password.change');

        // Only the fields in UpdateTeacherProfileService::EDITABLE.
        Route::patch('/profile', [UpdateTeacherProfileController::class, 'update'])
            ->middleware('throttle:20,1')
            ->name('teacher.profile.update');
    });

    // Creating a teacher is a school admin action (the desktop app), never a teacher's.
    Route::post('/register', [CreateTeacherController::class, 'createInstructor'])
        ->middleware([CheckSchoolAdminAccountStatus::class])
        ->name('teacher.register');
});
