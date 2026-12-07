<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\AdditionalFee\AdditionalFeePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AdditionalFee\AdditionalFeeController;
use App\Http\Controllers\AdditionalFee\AdditionalFeePaymentController;


Route::post('/', [AdditionalFeeController::class, 'createStudentAdditionalFees'])
    ->name('student-additional-fees.store')
    ->middleware(AdminCan::of(AdditionalFeePermissions::CREATE));
Route::get('/details/{feeId}', [AdditionalFeeController::class, "getAdditionalFeeDetails"])
     ->name('additional-fee-details')
     ->middleware(AdminCan::of(AdditionalFeePermissions::VIEW));

Route::get('/', [AdditionalFeeController::class, 'getAdditionalFees'])
    ->name('student-additional-fees.index')
    ->middleware(AdminCan::of(AdditionalFeePermissions::VIEW));

Route::get('/students/{studentId}/additional-fees', [AdditionalFeeController::class, 'getStudentAdditionalFeesStudentId'])
    ->name('students.additional-fees.index')
    ->middleware(AdminCan::of(AdditionalFeePermissions::VIEW));

Route::put('/{feeId}', [AdditionalFeeController::class, 'updateStudentAdditionalFees'])
    ->name('student-additional-fees.update')
    ->middleware(AdminCan::of(AdditionalFeePermissions::UPDATE));

Route::delete('/{feeId}', [AdditionalFeeController::class, 'deleteStudentAdditionalFees'])
    ->name('student-additional-fees.destroy')
    ->middleware(AdminCan::of(AdditionalFeePermissions::DELETE));

Route::post('/bulk-delete', [AdditionalFeeController::class, 'bulkDeleteStudentAdditionalFees'])
    ->name('student-additional-fees.bulk-delete')
    ->middleware(AdminCan::of(AdditionalFeePermissions::DELETE));

Route::post('/bulk-bill', [AdditionalFeeController::class, 'bulkBillStudents'])
    ->name('student-additional-fees.bulk-bill')
    ->middleware(AdminCan::of(AdditionalFeePermissions::CREATE));

Route::post('/pay', [AdditionalFeePaymentController::class, 'payAdditionalFees'])
    ->name('student-additional-fees.pay')
    ->middleware(AdminCan::of(AdditionalFeePermissions::PAY));

Route::post('/bulk-pay', [AdditionalFeePaymentController::class, 'bulkPayFees'])
    ->name('student-additional-fees.bulk-pay')
    ->middleware(AdminCan::of(AdditionalFeePermissions::PAY));

Route::get('/additional-fee-transactions', [AdditionalFeePaymentController::class, 'getAdditionalFeesTransactions'])
    ->name('additional-fee-transactions.index')
    ->middleware(AdminCan::of(AdditionalFeePermissions::VIEW));

Route::get('/transaction/{transactionId}', [AdditionalFeePaymentController::class, 'getTransactionDetails'])
    ->name('additional-fee-transactions.show')
    ->middleware(AdminCan::of(AdditionalFeePermissions::VIEW));

Route::delete('/transaction/{transactionId}', [AdditionalFeePaymentController::class, 'deleteTransaction'])
    ->name('additional-fee-transactions.destroy')
    ->middleware(AdminCan::of(AdditionalFeePermissions::DELETE));

Route::delete('/transaction/{transactionId}/reverse', [AdditionalFeePaymentController::class, 'reverseAdditionalFeesTransaction'])
    ->name('additional-fee-transactions.reverse')
    ->middleware(AdminCan::of(AdditionalFeePermissions::REVERSE));

Route::post('/transaction/bulk-reverse', [AdditionalFeePaymentController::class, 'bulkReverseTransaction'])
    ->name('additional-fee-transactions.bulk-reverse')
    ->middleware(AdminCan::of(AdditionalFeePermissions::REVERSE));


Route::post('/transaction/bulk-delete', [AdditionalFeePaymentController::class, 'bulkDeleteTransaction'])
    ->name('additional-fee-transactions.bulk-delete')
    ->middleware(AdminCan::of(AdditionalFeePermissions::DELETE));

Route::patch('/bulk-update', [AdditionalFeeController::class, "bulkUpdateAdditionalFee"])->name('bulk.update.additional.fee')->middleware(AdminCan::of(AdditionalFeePermissions::UPDATE));
Route::get('/student/additional-fees/status/{status}', [AdditionalFeeController::class, "getStudentAdditionalFees"])->name("get.student.additionalfee")->middleware(AdminCan::of(AdditionalFeePermissions::VIEW));
