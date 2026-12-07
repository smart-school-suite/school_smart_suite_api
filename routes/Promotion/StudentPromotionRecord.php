<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Promotion\PromotionPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Promotion\StudentPromotionRecordController;

Route::post('/promote', [StudentPromotionRecordController::class, 'promoteStudent'])->name('promote.promoteStudent')->middleware(AdminCan::of(PromotionPermissions::MANAGE));
Route::post('/bulk-promote', [StudentPromotionRecordController::class, 'bulkPromoteStudents'])->name('bulk.promoteStudents')->middleware(AdminCan::of(PromotionPermissions::MANAGE));
Route::post('/bulk-repeat', [StudentPromotionRecordController::class, 'bulkRepeatStudents'])->name('bulk.repeatStudents')->middleware(AdminCan::of(PromotionPermissions::MANAGE));
Route::post('/repeat', [StudentPromotionRecordController::class, 'repeatStudent'])->name('repeat.promoteStudent')->middleware(AdminCan::of(PromotionPermissions::MANAGE));
Route::get('/{recordId}/log', [StudentPromotionRecordController::class, 'getStudentPromotionLog'])->name('get.studentPromotionLog')->middleware(AdminCan::of(PromotionPermissions::VIEW));
Route::get('specialty/{specialty}/next-specialty', [StudentPromotionRecordController::class, 'getNextPromotionSpecialty'])->name('get.nextSpecialty')->middleware(AdminCan::of(PromotionPermissions::VIEW));
Route::get('/{recordId}/details', [StudentPromotionRecordController::class, 'getStudentPromotionDetails'])->name('get.promotionRecordDetails')->middleware(AdminCan::of(PromotionPermissions::VIEW));
Route::get('/', [StudentPromotionRecordController::class, 'getStudentPromotionRecords'])->name('get.promotionRecords')->middleware(AdminCan::of(PromotionPermissions::VIEW));
