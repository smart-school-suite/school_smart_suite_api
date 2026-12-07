<?php

use App\Support\Authorization\AdminCan;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Country\CountryController;
Route::get('/', [CountryController::class, 'getCountries'])
    ->name('countries.index')
    ->middleware(AdminCan::anyone());

Route::middleware(['auth:sanctum'])->group(function () {
    Route::post('/', [CountryController::class, 'createCountry'])
        ->name('countries.store')
        ->middleware(['auth:sanctum', AdminCan::platform()]);
    Route::put('/{countryId}', [CountryController::class, 'updateCountry'])
        ->name('countries.update')
        ->middleware(['auth:sanctum', AdminCan::platform()]);

    Route::delete('/{countryId}', [CountryController::class, 'deleteCountry'])
        ->name('countries.destroy')
        ->middleware(['auth:sanctum', AdminCan::platform()]);

    Route::post('/bulk-delete', [CountryController::class, 'bulkDeleteCountry'])
        ->name('countries.bulk-delete')
        ->middleware(['auth:sanctum', AdminCan::platform()]);

    Route::patch('/bulk-update', [CountryController::class, 'bulkUpdateCountry'])
        ->name('countries.bulk-update')
        ->middleware(['auth:sanctum', AdminCan::platform()]);
});
