<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\SystemJob\SystemJobPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Job\JobController;

Route::post('/jobs', [JobController::class, 'getJobs'])->name('get.jobs')->middleware(AdminCan::of(SystemJobPermissions::VIEW));
Route::get('/{jobId}', [JobController::class, 'getJobDetails'])->name('get.job')->middleware(AdminCan::of(SystemJobPermissions::VIEW));
Route::delete('/{jobId}/delete', [JobController::class, 'deleteJob'])->name('delete.jobs')->middleware(AdminCan::of(SystemJobPermissions::DELETE));
Route::get('/{jobId}/errors', [JobController::class, 'getJobErrors'])->name('get.jobErrors')->middleware(AdminCan::of(SystemJobPermissions::VIEW));
