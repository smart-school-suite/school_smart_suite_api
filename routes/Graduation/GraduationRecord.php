<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Graduation\GraduationPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Graduation\GraduationRecordController;

Route::get('/', [GraduationRecordController::class, 'getGraduationRecords'])->name('get.graduationRecords')->middleware(AdminCan::of(GraduationPermissions::VIEW));
Route::get('{recordId}/details', [GraduationRecordController::class, 'graduationDetails'])->name('get.graduationDetails')->middleware(AdminCan::of(GraduationPermissions::VIEW));
Route::post('/block', [GraduationRecordController::class, 'blockGraduation'])->name('block.graduationRecord')->middleware(AdminCan::of(GraduationPermissions::MANAGE));
Route::post('/unblock', [GraduationRecordController::class, 'unBlockGraduation'])->name('unblock.graduationRecord')->middleware(AdminCan::of(GraduationPermissions::MANAGE));
Route::post('/approve-eligibility', [GraduationRecordController::class, 'approveEligibility'])->name('graduationRecords.approveEligibility')->middleware(AdminCan::of(GraduationPermissions::MANAGE));
Route::post('/mark-ineligibility', [GraduationRecordController::class, 'markInEligible'])->name('graduationRecords.markInEligibility')->middleware(AdminCan::of(GraduationPermissions::MANAGE));
Route::post('/request-review', [GraduationRecordController::class, 'requestReview'])->name('graduationRecords.requestReview')->middleware(AdminCan::of(GraduationPermissions::MANAGE));
Route::post('/approve-continuation', [GraduationRecordController::class, 'approveContinuation'])->name('graduationRecords.approveContinuation')->middleware(AdminCan::of(GraduationPermissions::MANAGE));
Route::post('/approve-alumnus', [GraduationRecordController::class, 'confirmAlumnus'])->name('graduationRecords.confirmAlumnus')->middleware(AdminCan::of(GraduationPermissions::MANAGE));
