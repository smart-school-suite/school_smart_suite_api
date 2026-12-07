<?php

use App\Support\Authorization\AdminCan;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\PaymentMethod\PaymentMethodCategoryController;

Route::post('/create', [PaymentMethodCategoryController::class, 'createCategory'])->name('create.category')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::put('/{categoryId}/update', [PaymentMethodCategoryController::class, 'updateCategory'])->name('update.category')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::get('/', [PaymentMethodCategoryController::class, 'getCategory'])->name('get.category');
Route::delete('/{categoryId}/delete', [PaymentMethodCategoryController::class, 'deleteCategory'])->name('delete.category')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::post('/{categoryId}/activate', [PaymentMethodCategoryController::class, 'activateCategory'])->name('activate.category')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::post('/{categoryId}/deactivate', [PaymentMethodCategoryController::class, 'deactivateCategory'])->name('deactivate.category')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::get('/{categoryId}', [PaymentMethodCategoryController::class, 'getCategoryDetails'])->name('get.deatail');
