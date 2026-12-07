<?php

use App\Support\Authorization\AdminCan;
 use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ActivationCode\ActivationCodeTypeController;
use App\Http\Middleware\IdentifyTenant;

Route::post('/create', [ActivationCodeTypeController::class, "createActivationCodeType"])->name("create.activationCodeType")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::put('/update/{activationCodeTypeId}', [ActivationCodeTypeController::class, "updateActivationCodeType"])->name("update.activationCodeType")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::get('/', [ActivationCodeTypeController::class, "getActivationCodeType"])->name("get.activationCodeType")->middleware(AdminCan::anyone());
Route::get('/{activationCodeTypeId}', [ActivationCodeTypeController::class, "getActivationCodeTypeDetail"])->name("get.activationCodeType.details")->middleware(AdminCan::anyone());
Route::delete('/delete/{activationCodeTypeId}', [ActivationCodeTypeController::class, "deleteActivationCodeType"])->name("delete.activationCodeType")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::post('/activate/{activationCodeTypeId}', [ActivationCodeTypeController::class, "activationActivationCodeType"])->name("activate.activationCodeType")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::post('/deactivate/{activationCodeTypeId}', [ActivationCodeTypeController::class, "deactivateActivationCodeType"])->name("deactivate.activationCodeType")->middleware(['auth:sanctum', AdminCan::platform()]);
Route::middleware([IdentifyTenant::class])->get('/school/code-type', [ActivationCodeTypeController::class, "getActivationCodeTypeCountryId"])->name("get.activationCodeTypeSchoolBranch")->middleware(AdminCan::anyone());
