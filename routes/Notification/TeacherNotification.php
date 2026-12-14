<?php

use Illuminate\Support\Facades\Route;

// Prefix api/v1/teacher, auth:sanctum + IdentifyTenant (bootstrap/app.php).
Route::name('teacher.')->group(base_path('routes/Notification/Shared.php'));
