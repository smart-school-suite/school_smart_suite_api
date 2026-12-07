<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\TuitionFee\FeeWaiverPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\TuitionFee\TuitionFeeWaiverController;


Route::post('/', [TuitionFeeWaiverController::class, 'createFeeWaiver'])
    ->name('fee-waivers.store')
    ->middleware(AdminCan::of(FeeWaiverPermissions::CREATE));

Route::get('/', [TuitionFeeWaiverController::class, 'getAllFeeWaiver'])
    ->name('fee-waivers.index')
    ->middleware(AdminCan::of(FeeWaiverPermissions::VIEW));

Route::get('/student/{studentId}/', [TuitionFeeWaiverController::class, 'getByStudent'])
    ->name('students.fee-waivers.index')
    ->middleware(AdminCan::of(FeeWaiverPermissions::VIEW));

Route::put('/{feeWaiverId}', [TuitionFeeWaiverController::class, 'updateFeeWaiver'])
    ->name('fee-waivers.update')
    ->middleware(AdminCan::of(FeeWaiverPermissions::UPDATE));

Route::delete('/{feeWaiverId}', [TuitionFeeWaiverController::class, 'deleteFeeWaiver'])
    ->name('fee-waivers.destroy')
    ->middleware(AdminCan::of(FeeWaiverPermissions::DELETE));
