<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\TuitionFee\FeeSchedulePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\TuitionFee\TuitionFeeScheduleController;
use App\Http\Controllers\TuitionFee\TuitionFeeScheduleSlotController;
Route::get('/', [TuitionFeeScheduleController::class, 'getFeeSchedule'])->name('fee-schedule.index')->middleware(AdminCan::of(FeeSchedulePermissions::VIEW));
Route::delete('/{feeScheduleId}', [TuitionFeeScheduleController::class, 'deleteFeeSchedule'])->name('fee-schedule.delete')->middleware(AdminCan::of(FeeSchedulePermissions::DELETE));
Route::get('/student/{studentId}', [TuitionFeeScheduleController::class, 'getFeeScheduleStudentId'])->name('student-fee-schedule.get')->middleware(AdminCan::of(FeeSchedulePermissions::VIEW));
Route::get('{feeScheduleId}/slots/', [TuitionFeeScheduleSlotController::class, 'getFeeScheduleSlots'])->name('fee-schedule-slots.details')->middleware(AdminCan::of(FeeSchedulePermissions::VIEW));
Route::post('/slot/create/{feeScheduleId}', [TuitionFeeScheduleSlotController::class, 'createFeeScheduleSlots'])->name('fee-schedule-slots.create')->middleware(AdminCan::of(FeeSchedulePermissions::UPDATE));
Route::put('/slot/update/{feeScheduleId}', [TuitionFeeScheduleSlotController::class, 'updateFeeScheduleSlots'])->name('fee-schedule-slots')->middleware(AdminCan::of(FeeSchedulePermissions::UPDATE));
Route::post('/auto-generate', [TuitionFeeScheduleController::class, 'autoCreateFeePaymentSchedule'])->name('auto-generate.fee.schedule')->middleware(AdminCan::of(FeeSchedulePermissions::CREATE));
Route::get('/payment-schedule/student', [TuitionFeeScheduleController::class, 'getStudentFeeSchedule'])->name('get.student.fee.payment.shedule')->middleware(AdminCan::of(FeeSchedulePermissions::VIEW));
Route::get('/level/{levelId}/student/fee-schedule', [TuitionFeeScheduleController::class, "getStudentFeeScheduleLevelId"])->name("get.student.fee.shedule.by.levelId")->middleware(AdminCan::of(FeeSchedulePermissions::VIEW));
