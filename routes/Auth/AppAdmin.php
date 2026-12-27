<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\AppAdmin\ChangeAppAdminPassword;
use App\Http\Controllers\Auth\AppAdmin\CreateAppAdminController;
use App\Http\Controllers\Auth\AppAdmin\LoginAppAdminController;
use App\Http\Controllers\Auth\AppAdmin\ValidateOtpController;
use App\Http\Controllers\Auth\AppAdmin\GetAuthAppAdminController;
use App\Http\Controllers\Auth\AppAdmin\LogoutAppAdminController;
use App\Http\Controllers\Auth\AppAdmin\PasswordResetController;

Route::middleware('throttle:app-admin-auth')->group(function () {
    Route::post('/login', [LoginAppAdminController::class, 'loginAppAdmin'])
        ->name('app-admin.login');

    Route::post('/verify-otp', [ValidateOtpController::class, 'verifyAppAdminOtp'])
        ->name('app-admin.otp.verify');

    Route::post('/resend-otp', [ValidateOtpController::class, 'requestNewCode'])
        ->name('app-admin.otp.resend');

    Route::post('/password/reset', [PasswordResetController::class, 'resetAppAdminPassword'])
        ->name('app-admin.password.email');
    Route::post('/password/reset/verify-otp', [PasswordResetController::class, 'verifyAppAdminOtp'])
        ->name('app-admin.password.verify');
    Route::post('/password/reset/update', [PasswordResetController::class, 'changeAppAdminPasswordUnAuthenticated'])
        ->name('app-admin.password.update');
});

// The appAdmin guard only accepts app admin tokens; auth:sanctum would also
// let in students, teachers and school admins.
Route::middleware(['auth:appAdmin'])->group(function () {
    Route::post('/logout', [LogoutAppAdminController::class, 'logoutAppAdmin'])
        ->name('app-admin.logout');

    Route::get('/me', [GetAuthAppAdminController::class, 'getAuthAppAdmin'])
        ->name('app-admin.me');

    Route::post('/password/change', [ChangeAppAdminPassword::class, 'changeAppAdminPassword'])
        ->name('app-admin.password.change');

    // The first app admin is created with `php artisan app-admin:create`.
    Route::post('/register', [CreateAppAdminController::class, 'createAppAdmin'])
        ->name('app-admin.register');
});
