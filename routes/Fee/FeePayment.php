<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\TuitionFee\TuitionFeePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\TuitionFee\TuitionFeePaymentController;
use App\Http\Controllers\TuitionFee\TuitionFeeController;
use App\Http\Controllers\TuitionFee\TuitionFeeTransactionController;

    Route::post('/pay', [TuitionFeePaymentController::class, 'payTuitionFees'])
        ->name('tuition-fee-payments.store')
        ->middleware(AdminCan::of(TuitionFeePermissions::PAY));

    Route::get('/paid', [TuitionFeeController::class, 'getFeesPaid'])
        ->name('tuition-fee-payments.index')
        ->middleware(AdminCan::of(TuitionFeePermissions::VIEW));

    Route::get('/', [TuitionFeeController::class, 'getTuitionFees'])
        ->name('tuition-fees.index')
        ->middleware(AdminCan::of(TuitionFeePermissions::VIEW));

    Route::delete('/{feeId}', [TuitionFeeController::class, 'deleteFeePaid'])
        ->name('tuition-fee-payments.destroy')
        ->middleware(AdminCan::of(TuitionFeePermissions::DELETE));

    Route::get('/debtors', [TuitionFeeController::class, 'getFeeDebtors'])
        ->name('tuition-fee-debtors.index')
        ->middleware(AdminCan::of(TuitionFeePermissions::VIEW));

    Route::get('/transaction', [TuitionFeeTransactionController::class, 'getTuitionFeeTransactions'])
        ->name('tuition-fee-transactions.index')
        ->middleware(AdminCan::of(TuitionFeePermissions::VIEW));

    Route::get('/transaction/{transactionId}', [TuitionFeeTransactionController::class, 'getTuitionTransactionFeeDetails'])
        ->name('tuition-fee-transactions.show')
        ->middleware(AdminCan::of(TuitionFeePermissions::VIEW));

    Route::delete('/transaction/{transactionId}/reverse', [TuitionFeeTransactionController::class, 'reverseTuitionFeeTransaction'])
        ->name('tuition-fee-transactions.reverse')
        ->middleware(AdminCan::of(TuitionFeePermissions::REVERSE));

    Route::delete('/transaction/{transactionId}', [TuitionFeeTransactionController::class, 'deleteTuitionFeeTransaction'])
        ->name('tuition-fee-transactions.destroy')
        ->middleware(AdminCan::of(TuitionFeePermissions::DELETE));

    Route::post('/transaction/bulk-delete', [TuitionFeeTransactionController::class, 'bulkDeleteTuitionFeeTransactions'])
        ->name('tuition-fee-transactions.bulk-delete')
        ->middleware(AdminCan::of(TuitionFeePermissions::DELETE));

    Route::post('/transaction/bulk-reverse', [TuitionFeeTransactionController::class, 'bulkReverseTuitionFeeTransaction'])
        ->name('tuition-fee-transactions.bulk-reverse')
        ->middleware(AdminCan::of(TuitionFeePermissions::REVERSE));

    Route::get('/student/transactions', [TuitionFeePaymentController::class, "getStudentFinancialTransactions"])->name("get.student.financial.transactions")->middleware(AdminCan::of(TuitionFeePermissions::VIEW));

