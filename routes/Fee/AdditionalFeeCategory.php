<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\AdditionalFee\AdditionalFeeCategoryPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AdditionalFee\AdditionalFeeCategoryController;


Route::post('/', [AdditionalFeeCategoryController::class, 'createAddtionalFeeCategory'])
    ->name('additional-fee-categories.store')
    ->middleware(AdminCan::of(AdditionalFeeCategoryPermissions::CREATE));

Route::get('/', [AdditionalFeeCategoryController::class, 'getAdditionalFeeCategory'])
    ->name('additional-fee-categories.index')
    ->middleware(AdminCan::of(AdditionalFeeCategoryPermissions::VIEW));

Route::put('/{feeCategoryId}', [AdditionalFeeCategoryController::class, 'updateAdditionalFeeCategory'])
    ->name('additional-fee-categories.update')
    ->middleware(AdminCan::of(AdditionalFeeCategoryPermissions::UPDATE));

Route::delete('/{feeCategoryId}', [AdditionalFeeCategoryController::class, 'deleteAdditionalFeeCategory'])
    ->name('additional-fee-categories.destroy')
    ->middleware(AdminCan::of(AdditionalFeeCategoryPermissions::DELETE));
