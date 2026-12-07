<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Election\ElectionApplicationPermissions;
use App\Http\Controllers\Election\ElectionApplicationController;
use Illuminate\Support\Facades\Route;

Route::post('/', [ElectionApplicationController::class, 'createElectionApplication'])->name('election-applications.store')->middleware(AdminCan::anyone());
Route::get('/', [ElectionApplicationController::class, 'getAllElectionApplication'])->name('election-applications.index')->middleware(AdminCan::of(ElectionApplicationPermissions::VIEW));
Route::get('/mine', [ElectionApplicationController::class, 'getMyApplications'])->name('election-applications.mine')->middleware(AdminCan::anyone());
Route::get('/mine/election/{electionId}', [ElectionApplicationController::class, 'getMyApplications'])->name('election-applications.mine.election')->middleware(AdminCan::anyone());
Route::get('/student/election/{electionId}', [ElectionApplicationController::class, 'getMyApplications'])->name('get.student.election.applications')->middleware(AdminCan::anyone());
Route::get('/elections/{electionId}', [ElectionApplicationController::class, 'getApplications'])->name('elections.applications.index')->middleware(AdminCan::of(ElectionApplicationPermissions::VIEW));

Route::post('/bulk-approve', [ElectionApplicationController::class, 'bulkApproveApplication'])->name('election-applications.bulk-approve')->middleware(AdminCan::of(ElectionApplicationPermissions::REVIEW));
Route::post('/bulk-reject', [ElectionApplicationController::class, 'bulkRejectApplication'])->name('election-applications.bulk-reject')->middleware(AdminCan::of(ElectionApplicationPermissions::REVIEW));
Route::post('/bulk-delete', [ElectionApplicationController::class, 'bulkDeleteApplication'])->name('election-applications.bulk-delete')->middleware(AdminCan::of(ElectionApplicationPermissions::DELETE));

Route::put('/{applicationId}/approve', [ElectionApplicationController::class, 'approveApplication'])->name('election-applications.approve')->middleware(AdminCan::of(ElectionApplicationPermissions::REVIEW));
Route::put('/{applicationId}/reject', [ElectionApplicationController::class, 'rejectApplication'])->name('election-applications.reject')->middleware(AdminCan::of(ElectionApplicationPermissions::REVIEW));
Route::post('/{applicationId}/withdraw', [ElectionApplicationController::class, 'withdrawApplication'])->name('election-applications.withdraw')->middleware(AdminCan::anyone());
Route::get('/{applicationId}', [ElectionApplicationController::class, 'getApplicationDetails'])->name('get.application.details')->middleware(AdminCan::of(ElectionApplicationPermissions::VIEW));
Route::put('/{applicationId}', [ElectionApplicationController::class, 'updateApplication'])->name('election-applications.update')->middleware(AdminCan::of(ElectionApplicationPermissions::UPDATE));
Route::delete('/{applicationId}', [ElectionApplicationController::class, 'deleteApplication'])->name('election-applications.destroy')->middleware(AdminCan::of(ElectionApplicationPermissions::DELETE));
