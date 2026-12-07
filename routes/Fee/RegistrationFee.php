<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\RegistrationFee\RegistrationFeePermissions;
use App\Http\Controllers\RegistrationFee\RegistrationFeeController;
use App\Http\Controllers\RegistrationFee\RegistrationFeePaymentController;
use App\Http\Controllers\RegistrationFee\RegistrationFeeTransactionController;
use Illuminate\Support\Facades\Route;

    // Pay registration fee for a student
    Route::post('/pay', [RegistrationFeePaymentController::class, 'payRegistrationFee'])
        ->name('registration-fee-payments.store')
        ->middleware(AdminCan::of(RegistrationFeePermissions::PAY));

    // Get all registration fees
    Route::get('/', [RegistrationFeeController::class, 'getRegistrationFees'])
        ->name('registration-fees.index')
        ->middleware(AdminCan::of(RegistrationFeePermissions::VIEW));

    // Get all registration fee transactions
    Route::get('/transactions', [RegistrationFeeTransactionController::class, 'getRegistrationFeeTransactions'])
        ->name('registration-fee-transactions.index')
        ->middleware(AdminCan::of(RegistrationFeePermissions::VIEW));

    // Reverse a specific registration fee transaction
    Route::delete('/transation/{transactionId}/reverse', [RegistrationFeeTransactionController::class, 'reverseRegistrationFeeTransaction'])
        ->name('registration-fee-transactions.reverse')
        ->middleware(AdminCan::of(RegistrationFeePermissions::REVERSE));

    // Bulk delete registration fee transactions
    Route::post('/transaction/bulk-delete', [RegistrationFeeTransactionController::class, 'bulkDeleteRegistrationFeeTransactions'])
        ->name('registration-fee-transactions.bulk-delete')
        ->middleware(AdminCan::of(RegistrationFeePermissions::DELETE));

    // Bulk reverse registration fee transactions
    Route::post('/transaction/bulk-reverse', [RegistrationFeeTransactionController::class, 'bulkReverseRegistrationFeeTransaction'])
        ->name('registration-fee-transactions.bulk-reverse')
        ->middleware(AdminCan::of(RegistrationFeePermissions::REVERSE));

    // Bulk pay registration fees for multiple students
    Route::post('/bulk-pay', [RegistrationFeePaymentController::class, 'bulkPayRegistrationFee'])
        ->name('registration-fee-payments.bulk-pay')
        ->middleware(AdminCan::of(RegistrationFeePermissions::PAY));

    Route::get('/{feeId}', [RegistrationFeeController::class, 'registrationFeeDetails'])->name('registrationFee.details')->middleware(AdminCan::of(RegistrationFeePermissions::VIEW));

    Route::get('/transaction/{transactionId}', [RegistrationFeeTransactionController::class, 'getRegistrationFeeTransactionDetails'])->name('registrationFee.Transaction.details')->middleware(AdminCan::of(RegistrationFeePermissions::VIEW));

    Route::delete('/transaction/{delete}', [RegistrationFeeTransactionController::class, "deleteRegistrationFeeTransaction"])->name('delete.registration.fee.transaction')->middleware(AdminCan::of(RegistrationFeePermissions::DELETE));

    Route::post('/bulk-delete', [RegistrationFeeController::class, 'bulkDeleteRegistrationFee'])->name('bulk.delete.registration.fee')->middleware(AdminCan::of(RegistrationFeePermissions::DELETE));

    Route::delete('/{feeId}', [RegistrationFeeController::class, 'deleteRegistrationFee'])->name('delete.registration.fee')->middleware(AdminCan::of(RegistrationFeePermissions::DELETE));

    Route::get('/student/registration-fees', [RegistrationFeeController::class, 'getStudentRegistrationFee'])->name("get.student.registration.fees")->middleware(AdminCan::of(RegistrationFeePermissions::VIEW));

