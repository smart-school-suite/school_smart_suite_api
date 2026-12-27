<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AdditionalFee\AdditionalFeeCategoryController;


Route::post('/', [AdditionalFeeCategoryController::class, 'createAddtionalFeeCategory'])
    ->name('additional-fee-categories.store');

Route::post('/import', [AdditionalFeeCategoryController::class, 'importAdditionalFeeCategories'])
    ->name('additional-fee-categories.import');

Route::post('/bulk-activate', [AdditionalFeeCategoryController::class, 'bulkActivateAdditionalFeeCategory'])
    ->name('additional-fee-categories.bulk-activate');

Route::post('/bulk-deactivate', [AdditionalFeeCategoryController::class, 'bulkDeactivateAdditionalFeeCategory'])
    ->name('additional-fee-categories.bulk-deactivate');

Route::patch('/{feeCategoryId}/activate', [AdditionalFeeCategoryController::class, 'activateAdditionalFeeCategory'])
    ->name('additional-fee-categories.activate');

Route::patch('/{feeCategoryId}/deactivate', [AdditionalFeeCategoryController::class, 'deactivateAdditionalFeeCategory'])
    ->name('additional-fee-categories.deactivate');

Route::get('/', [AdditionalFeeCategoryController::class, 'getAdditionalFeeCategory'])
    ->name('additional-fee-categories.index');

Route::get('/{feeCategoryId}', [AdditionalFeeCategoryController::class, 'getAdditionalFeeCategoryDetails'])
    ->name('additional-fee-categories.details');

Route::put('/{feeCategoryId}', [AdditionalFeeCategoryController::class, 'updateAdditionalFeeCategory'])
    ->name('additional-fee-categories.update');

Route::delete('/{feeCategoryId}', [AdditionalFeeCategoryController::class, 'deleteAdditionalFeeCategory'])
    ->name('additional-fee-categories.destroy');
