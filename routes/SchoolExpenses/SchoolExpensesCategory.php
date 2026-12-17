<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SchoolExpense\SchoolExpenseCategoryController;

Route::post('/', [SchoolExpenseCategoryController::class, 'createCategory'])
    ->name('expense-categories.store');

Route::get('/', [SchoolExpenseCategoryController::class, 'getCategory'])
    ->name('expense-categories.index');

Route::post('/bulk-activate', [SchoolExpenseCategoryController::class, 'bulkActivateCategory'])
    ->name('expense-categories.bulk-activate');

Route::post('/bulk-deactivate', [SchoolExpenseCategoryController::class, 'bulkDeactivateCategory'])
    ->name('expense-categories.bulk-deactivate');

Route::patch('/{categoryId}/activate', [SchoolExpenseCategoryController::class, 'activateCategory'])
    ->name('expense-categories.activate');

Route::patch('/{categoryId}/deactivate', [SchoolExpenseCategoryController::class, 'deactivateCategory'])
    ->name('expense-categories.deactivate');

Route::put('/{categoryId}', [SchoolExpenseCategoryController::class, 'updateCategory'])
    ->name('expense-categories.update');

Route::delete('/{categoryId}', [SchoolExpenseCategoryController::class, 'deleteCategory'])
    ->name('expense-categories.destroy');
