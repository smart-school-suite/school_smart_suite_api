<?php

use App\Http\Controllers\Notification\NotificationController;
use Illuminate\Support\Facades\Route;

// Prefix api/v1/school-admin, auth:sanctum + IdentifyTenant (bootstrap/app.php).
Route::name('school-admin.')->group(function () {
    require base_path('routes/Notification/Shared.php');

    // Misspelt path the desktop app calls; kept so it keeps working.
    Route::post('/notificaiton/read', [NotificationController::class, 'readAllNofications'])->name('notification.readAllLegacy');
});
