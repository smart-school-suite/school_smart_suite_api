<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Election\ElectionRolePermissions;
use App\Http\Controllers\Election\ElectionOfficeController;
use Illuminate\Support\Facades\Route;

// Office holders (elected, appointed and replacement) and tenure history
Route::get('/holders', [ElectionOfficeController::class, 'getOfficeHolders'])->name('election-office.holders.index')->middleware(AdminCan::of(ElectionRolePermissions::VIEW));
Route::get('/holders/current', [ElectionOfficeController::class, 'getCurrentOfficeHolders'])->name('election-office.holders.current')->middleware(AdminCan::of(ElectionRolePermissions::VIEW));
Route::post('/holders/appoint', [ElectionOfficeController::class, 'appointOfficeHolder'])->name('election-office.holders.appoint')->middleware(AdminCan::of(ElectionRolePermissions::UPDATE));
Route::get('/holders/{holderId}', [ElectionOfficeController::class, 'getOfficeHolderDetails'])->name('election-office.holders.show')->middleware(AdminCan::of(ElectionRolePermissions::VIEW));
Route::post('/holders/{holderId}/replace', [ElectionOfficeController::class, 'replaceOfficeHolder'])->name('election-office.holders.replace')->middleware(AdminCan::of(ElectionRolePermissions::UPDATE));
Route::post('/holders/{holderId}/terminate', [ElectionOfficeController::class, 'terminateOfficeHolder'])->name('election-office.holders.terminate')->middleware(AdminCan::of(ElectionRolePermissions::UPDATE));
Route::get('/history/{participantType}/{participantId}', [ElectionOfficeController::class, 'getParticipantHistory'])
    ->whereIn('participantType', ['student', 'teacher', 'school_admin'])
    ->name('election-office.participant-history')
    ->middleware(AdminCan::of(ElectionRolePermissions::VIEW));
