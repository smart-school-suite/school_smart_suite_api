<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AppAdmin\AppAdminController;

// App admins only: these manage platform administrator accounts.
Route::middleware(['auth:appAdmin'])->group(function () {
    // Get all application administrators
    Route::get('/admins', [AppAdminController::class, 'getAppAdmins'])
        ->name('admins.index');

    // Update a specific application administrator
    Route::put('/admins/{appAdminId}', [AppAdminController::class, 'updateAppAdmin'])
        ->name('admins.update');

    // Delete a specific application administrator
    Route::delete('/admins/{appAdminId}', [AppAdminController::class, 'deleteAppAdmin'])
        ->name('admins.destroy');
});
