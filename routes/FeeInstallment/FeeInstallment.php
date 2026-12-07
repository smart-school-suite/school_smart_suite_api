<?php

use App\Support\Authorization\AdminCan;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\TuitionFee\TuitionFeeInstallmentController;
use App\Http\Middleware\IdentifyTenant;

Route::get('/', [TuitionFeeInstallmentController::class, 'getFeeInstallment'])->name("fee-installment.get")->middleware(AdminCan::anyone());
Route::post('/', [TuitionFeeInstallmentController::class, 'createFeeInstallment'])->name('fee-installment.create')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::patch('/{installmentId}', [TuitionFeeInstallmentController::class, 'updateFeeInstallment'])->name('fee-installment.update')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::delete('/{installmentId}', [TuitionFeeInstallmentController::class, 'deleteFeeInstallment'])->name('fee-installment.delete')->middleware(['auth:sanctum', AdminCan::platform()]);
Route::middleware( [IdentifyTenant::class])->get('/status/active', [TuitionFeeInstallmentController::class, 'getActiveFeeInstallment'])->name("fee-installment.get.active")->middleware(AdminCan::anyone());
