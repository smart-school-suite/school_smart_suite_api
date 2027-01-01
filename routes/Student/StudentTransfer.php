<?php

use App\Http\Controllers\Student\StudentTransferRequestController;
use Illuminate\Support\Facades\Route;

// Transfer requests between school branches (prefix api/v1/student-transfer).
// School admins only (CheckSchoolAdminAccountStatus on the group); each
// request is visible to the branch that sent it and the one it was sent to.

Route::get('/', [StudentTransferRequestController::class, 'index'])->name('student-transfers.index');
Route::get('/destinations', [StudentTransferRequestController::class, 'destinations'])->name('student-transfers.destinations');
Route::get('/eligibility/{studentId}', [StudentTransferRequestController::class, 'eligibility'])->name('student-transfers.eligibility');
Route::post('/', [StudentTransferRequestController::class, 'store'])->name('student-transfers.store');
Route::get('/{transferRequestId}', [StudentTransferRequestController::class, 'show'])->name('student-transfers.show');
Route::post('/{transferRequestId}/approve', [StudentTransferRequestController::class, 'approve'])->name('student-transfers.approve');
Route::post('/{transferRequestId}/reject', [StudentTransferRequestController::class, 'reject'])->name('student-transfers.reject');
Route::post('/{transferRequestId}/cancel', [StudentTransferRequestController::class, 'cancel'])->name('student-transfers.cancel');
