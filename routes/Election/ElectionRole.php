<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Election\ElectionRolePermissions;
use App\Http\Controllers\Election\ElectionRoleController;
use Illuminate\Support\Facades\Route;

// Election positions
Route::post('/', [ElectionRoleController::class, 'createElectionRole'])->name('election-roles.store')->middleware(AdminCan::of(ElectionRolePermissions::CREATE));
Route::get('/', [ElectionRoleController::class, 'getAllElectionRoles'])->name('election-roles.index')->middleware(AdminCan::of(ElectionRolePermissions::VIEW));
Route::get('/office-terms', [ElectionRoleController::class, 'getOfficeTerms'])->name('election-roles.office-terms.index')->middleware(AdminCan::of(ElectionRolePermissions::VIEW));
Route::get('/elections/{electionId}/roles', [ElectionRoleController::class, 'getElectionRolesByElectionId'])->name('get.election-roles.by-election.id')->middleware(AdminCan::of(ElectionRolePermissions::VIEW));
Route::get('/election/{electionId}/active-roles', [ElectionRoleController::class, 'getActiveRoles'])->name('elections.roles.active')->middleware(AdminCan::of(ElectionRolePermissions::VIEW));
Route::get('/student/election/{electionId}', [ElectionRoleController::class, 'getActiveRoles'])->name('get.election.roles')->middleware(AdminCan::of(ElectionRolePermissions::VIEW));

Route::post('/bulk-delete', [ElectionRoleController::class, 'bulkDeleteRole'])->name('election-roles.bulk-delete')->middleware(AdminCan::of(ElectionRolePermissions::DELETE));
Route::patch('/bulk-update', [ElectionRoleController::class, 'bulkUpdateElectionRole'])->name('election-roles.bulk-update')->middleware(AdminCan::of(ElectionRolePermissions::UPDATE));
Route::post('/bulk-activate', [ElectionRoleController::class, 'bulkActivateRole'])->name('election-roles.bulk-activate')->middleware(AdminCan::of(ElectionRolePermissions::UPDATE));
Route::post('/bulk-deactivate', [ElectionRoleController::class, 'bulkDeactivateRole'])->name('election-roles.bulk-deactivate')->middleware(AdminCan::of(ElectionRolePermissions::UPDATE));

Route::put('/{electionRoleId}/office-term', [ElectionRoleController::class, 'configureOfficeTerm'])->name('election-roles.office-term.configure')->middleware(AdminCan::of(ElectionRolePermissions::UPDATE));
Route::post('/{electionRoleId}/activate', [ElectionRoleController::class, 'activateRole'])->name('election-roles.activate')->middleware(AdminCan::of(ElectionRolePermissions::UPDATE));
Route::post('/{electionRoleId}/deactivate', [ElectionRoleController::class, 'deactivateRole'])->name('election-roles.deactivate')->middleware(AdminCan::of(ElectionRolePermissions::UPDATE));
Route::get('/{electionRoleId}', [ElectionRoleController::class, 'getElectionRoleDetails'])->name('get.election.role.details')->middleware(AdminCan::of(ElectionRolePermissions::VIEW));
Route::put('/{electionRoleId}', [ElectionRoleController::class, 'updateElectionRole'])->name('election-roles.update')->middleware(AdminCan::of(ElectionRolePermissions::UPDATE));
Route::delete('/{electionRoleId}', [ElectionRoleController::class, 'deleteElectionRole'])->name('election-roles.destroy')->middleware(AdminCan::of(ElectionRolePermissions::DELETE));
