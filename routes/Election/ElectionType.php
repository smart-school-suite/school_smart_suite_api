<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Election\ElectionRolePermissions;
use App\Http\Controllers\Election\ElectionTypeController;
use Illuminate\Support\Facades\Route;

Route::post('/', [ElectionTypeController::class, 'createElectionType'])->name('create.election.types')->middleware(AdminCan::of(ElectionRolePermissions::CREATE));
Route::get('/', [ElectionTypeController::class, 'getElectionType'])->name('get.electiontypes')->middleware(AdminCan::of(ElectionRolePermissions::VIEW));
Route::get('/active', [ElectionTypeController::class, 'getActiveElectionType'])->name('get.active.election.types')->middleware(AdminCan::of(ElectionRolePermissions::VIEW));
Route::patch('/bulk-update', [ElectionTypeController::class, 'bulkUpdateElectionType'])->name('bulk.update.election.types')->middleware(AdminCan::of(ElectionRolePermissions::UPDATE));
Route::post('/bulk/activate', [ElectionTypeController::class, 'bulkActivateElectionType'])->name('bulk.activate.election.types')->middleware(AdminCan::of(ElectionRolePermissions::UPDATE));
Route::post('/bulk/deactivate', [ElectionTypeController::class, 'bulkDeactivateElectionType'])->name('bulk.deactivate.election.types')->middleware(AdminCan::of(ElectionRolePermissions::UPDATE));
Route::post('/activate/{electionTypeId}', [ElectionTypeController::class, 'activateElectionType'])->name('activate.election.types')->middleware(AdminCan::of(ElectionRolePermissions::UPDATE));
Route::post('/deactivate/{electionTypeId}', [ElectionTypeController::class, 'deactivateElectionType'])->name('deactivate.election.type')->middleware(AdminCan::of(ElectionRolePermissions::UPDATE));
Route::get('/{electionTypeId}', [ElectionTypeController::class, 'getElectionTypeDetails'])->name('get.election.type.details')->middleware(AdminCan::of(ElectionRolePermissions::VIEW));
Route::put('/{electionTypeId}', [ElectionTypeController::class, 'updateElectionType'])->name('update.election.type')->middleware(AdminCan::of(ElectionRolePermissions::UPDATE));
Route::delete('/{electionTypeId}', [ElectionTypeController::class, 'deleteElectionType'])->name('delete.election.type')->middleware(AdminCan::of(ElectionRolePermissions::DELETE));
