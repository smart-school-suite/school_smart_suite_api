<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Graduation\GraduationPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Graduation\GraduationBatchController;

Route::get('/', [GraduationBatchController::class, 'getGraduationBatches'])->name('get.graduationBatches')->middleware(AdminCan::of(GraduationPermissions::VIEW));
Route::get('{batchId}/details', [GraduationBatchController::class, 'getGraduationBatchDetails'])->name('get.graduationBatch')->middleware(AdminCan::of(GraduationPermissions::VIEW));
Route::put('{batchId}/update', [GraduationBatchController::class, 'updateGraduationBatch'])->name('update.graduationBatches')->middleware(AdminCan::of(GraduationPermissions::MANAGE));
