<?php

use Illuminate\Support\Facades\Route;

// Prefix api/v1/student, auth:sanctum + IdentifyTenant (bootstrap/app.php).
Route::name('student.')->group(base_path('routes/Notification/Shared.php'));
