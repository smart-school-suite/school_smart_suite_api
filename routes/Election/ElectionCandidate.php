<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Election\ElectionApplicationPermissions;
use App\Http\Controllers\Election\ElectionCandidateController;
use Illuminate\Support\Facades\Route;

Route::get('/', [ElectionCandidateController::class, 'getElectionCandidates'])->name('get.candidates')->middleware(AdminCan::of(ElectionApplicationPermissions::VIEW));
Route::get('/election/{electionId}', [ElectionCandidateController::class, 'getCandidatesByElection'])->name('get.candidates.by.election')->middleware(AdminCan::of(ElectionApplicationPermissions::VIEW));
Route::get('/election/{electionId}/ballot', [ElectionCandidateController::class, 'getBallot'])->name('get.election.ballot')->middleware(AdminCan::anyone());
Route::post('/bulk/reinstate', [ElectionCandidateController::class, 'bulkReinstateCandidate'])->name('bulk.reinstate.candidate')->middleware(AdminCan::of(ElectionApplicationPermissions::REVIEW));
Route::post('/bulk/disqualify', [ElectionCandidateController::class, 'bulkDisqualifyCandidate'])->name('bulk.disqualify.candidate')->middleware(AdminCan::of(ElectionApplicationPermissions::REVIEW));
Route::post('/disqualify/{candidateId}', [ElectionCandidateController::class, 'disqualifyCandidate'])->name('disqualify.candidate')->middleware(AdminCan::of(ElectionApplicationPermissions::REVIEW));
Route::post('/reinstate/{candidateId}', [ElectionCandidateController::class, 'reinstateCandidate'])->name('reinstate.candidate')->middleware(AdminCan::of(ElectionApplicationPermissions::REVIEW));
Route::get('/{candidateId}/details', [ElectionCandidateController::class, 'getElectionCandidateDetails'])->name('get.candidate.details')->middleware(AdminCan::of(ElectionApplicationPermissions::VIEW));
