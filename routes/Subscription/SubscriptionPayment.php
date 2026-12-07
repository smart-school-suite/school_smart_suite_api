<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Subscription\SubscriptionPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Subscription\SubscriptionPaymentController;
use App\Http\Middleware\IdentifyTenant;

Route::middleware(['auth:sanctum', IdentifyTenant::class])->group(function () {
    Route::get('/transaction', [SubscriptionPaymentController::class, 'getTransactions'])->name('get.subscription.transactions')->middleware(AdminCan::of(SubscriptionPermissions::VIEW));
    Route::delete('/transaction/{transactionId}', [SubscriptionPaymentController::class, 'deleteTransaction'])->name('delete.subscription.transactions')->middleware(AdminCan::of(SubscriptionPermissions::MANAGE));
    Route::get('/transaction/{transactionId}', [SubscriptionPaymentController::class, 'getTransactionDetails'])->name('get.transaction.details')->middleware(AdminCan::of(SubscriptionPermissions::VIEW));
});
