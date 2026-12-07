<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Resit\ResitFeePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Resit\ResitPaymentController;


Route::post('/pay-resit', [ResitPaymentController::class, 'payResit'])
 ->name('resit-payments.pay')
 ->middleware(AdminCan::of(ResitFeePermissions::PAY));

Route::get('/resit-transactions', [ResitPaymentController::class, 'getResitPaymentTransactions'])
 ->name('resit-transactions.index')
 ->middleware(AdminCan::of(ResitFeePermissions::VIEW));

Route::delete('/resit-transactions/{transactionId}', [ResitPaymentController::class, 'deleteFeePaymentTransaction'])
 ->name('resit-transactions.destroy')
 ->middleware(AdminCan::of(ResitFeePermissions::DELETE));

Route::get('/resit-transactions/{transactionId}', [ResitPaymentController::class, 'getTransactionDetails'])
 ->name('resit-transactions.show')
 ->middleware(AdminCan::of(ResitFeePermissions::VIEW));


Route::delete('/resit-transactions/{transactionId}/reverse', [ResitPaymentController::class, 'reverseTransaction'])
 ->name('resit-transactions.reverse')
 ->middleware(AdminCan::of(ResitFeePermissions::REVERSE));

Route::post('/bulk-pay', [ResitPaymentController::class, 'bulkPayStudentResit'])
->name('student-resits.bulk-pay')
->middleware(AdminCan::of(ResitFeePermissions::PAY));

Route::post('/resit-transactions/bulk-delete', [ResitPaymentController::class, 'bulkDeleteStudentResitTransactions'])
->name('resit-transactions.bulk-delete')
->middleware(AdminCan::of(ResitFeePermissions::DELETE));


Route::post('/resit-transactions/bulk-reverse', [ResitPaymentController::class, 'bulkReverseTransaction'])
->name('resit-transactions.bulk-reverse')
->middleware(AdminCan::of(ResitFeePermissions::REVERSE));
