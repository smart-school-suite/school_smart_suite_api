<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Election\ElectionPermissions;
use App\Http\Controllers\Election\ElectionController;
use App\Http\Controllers\Election\ElectionOfficeController;
use App\Http\Controllers\Election\ElectionResultController;
use App\Http\Controllers\Election\ElectionVoteController;
use App\Http\Controllers\Stats\ElectionStatController;
use Illuminate\Support\Facades\Route;

Route::get('/stats/{year}', [ElectionStatController::class, 'getElectionStats'])->name('election.stats')->middleware(AdminCan::of(ElectionPermissions::VIEW));

// Elections
Route::post('/', [ElectionController::class, 'createElection'])->name('elections.store')->middleware(AdminCan::of(ElectionPermissions::CREATE));
Route::get('/', [ElectionController::class, 'getElections'])->name('elections.index')->middleware(AdminCan::of(ElectionPermissions::VIEW));
Route::get('/past', [ElectionController::class, 'getPastElections'])->name('get.past.elections')->middleware(AdminCan::of(ElectionPermissions::VIEW));
Route::get('/history', [ElectionResultController::class, 'getElectionHistory'])->name('elections.history')->middleware(AdminCan::of(ElectionPermissions::VIEW));
// Winners now come from office holders (previous endpoint names)
Route::get('/past-election-winners', [ElectionResultController::class, 'getElectionHistory'])->name('elections.winners.past')->middleware(AdminCan::of(ElectionPermissions::VIEW));
Route::get('/current-election-winners', [ElectionOfficeController::class, 'getCurrentOfficeHolders'])->name('elections.winners.current')->middleware(AdminCan::of(ElectionPermissions::VIEW));
Route::get('/my-elections', [ElectionController::class, 'getMyElections'])->name('elections.mine')->middleware(AdminCan::anyone());
Route::get('/student/upcoming-elections', [ElectionController::class, 'getMyElections'])->name('upcoming-elections.student.get')->middleware(AdminCan::anyone());
Route::post('/bulk-delete', [ElectionController::class, 'bulkDeleteElection'])->name('elections.bulk-delete')->middleware(AdminCan::of(ElectionPermissions::DELETE));
Route::patch('/bulk-update', [ElectionController::class, 'bulkUpdateElection'])->name('elections.bulk-update')->middleware(AdminCan::of(ElectionPermissions::UPDATE));

// Voting
Route::post('/cast-vote', [ElectionVoteController::class, 'castVote'])->name('elections.vote')->middleware(AdminCan::anyone());
Route::get('/{electionId}/my-ballot', [ElectionVoteController::class, 'getMyBallotStatus'])->name('elections.ballot.mine')->middleware(AdminCan::anyone());

// Lifecycle
Route::post('/{electionId}/publish', [ElectionController::class, 'publishElection'])->name('elections.publish')->middleware(AdminCan::of(ElectionPermissions::UPDATE));
Route::post('/{electionId}/cancel', [ElectionController::class, 'cancelElection'])->name('elections.cancel')->middleware(AdminCan::of(ElectionPermissions::UPDATE));
Route::post('/{electionId}/close-voting', [ElectionController::class, 'closeVoting'])->name('elections.close-voting')->middleware(AdminCan::of(ElectionPermissions::UPDATE));

// Participants & eligibility
Route::get('/{electionId}/participants', [ElectionController::class, 'getParticipants'])->name('elections.participants.index')->middleware(AdminCan::of(ElectionPermissions::VIEW));
Route::put('/{electionId}/participants', [ElectionController::class, 'configureParticipants'])->name('elections.participants.configure')->middleware(AdminCan::of(ElectionPermissions::UPDATE));
Route::post('/{electionId}/participants/refresh', [ElectionController::class, 'refreshParticipants'])->name('elections.participants.refresh')->middleware(AdminCan::of(ElectionPermissions::UPDATE));
Route::post('/{electionId}/participants/from/{targetElectionId}', [ElectionController::class, 'copyParticipants'])->name('elections.participants.copy')->middleware(AdminCan::of(ElectionPermissions::UPDATE));
// Previous endpoint names
Route::get('/{electionId}/allowed-participants', [ElectionController::class, 'getParticipants'])->name('elections.allowed-participants.index')->middleware(AdminCan::of(ElectionPermissions::VIEW));
Route::post('/{electionId}/allowed-participants', [ElectionController::class, 'configureParticipants'])->name('elections.allowed-participants.store')->middleware(AdminCan::of(ElectionPermissions::UPDATE));
Route::post('/{electionId}/allowed-participants/from/{targetElectionId}', [ElectionController::class, 'copyParticipants'])->name('elections.allowed-participants.store-from-other')->middleware(AdminCan::of(ElectionPermissions::UPDATE));

// Results (derived from votes)
Route::get('/{electionId}/results', [ElectionResultController::class, 'getElectionResults'])->name('elections.results.show')->middleware(AdminCan::of(ElectionPermissions::VIEW));
Route::get('/{electionId}/live-results', [ElectionResultController::class, 'getElectionResults'])->name('get.live.election.results')->middleware(AdminCan::of(ElectionPermissions::VIEW));
Route::get('/{electionId}/past-results', [ElectionResultController::class, 'getElectionResults'])->name('get.past.election.results')->middleware(AdminCan::of(ElectionPermissions::VIEW));
Route::get('/{electionId}/current-result', [ElectionResultController::class, 'getElectionResults'])->name('get.current.election-results')->middleware(AdminCan::of(ElectionPermissions::VIEW));
Route::post('/{electionId}/results/publish', [ElectionResultController::class, 'publishResults'])->name('elections.results.publish')->middleware(AdminCan::of(ElectionPermissions::UPDATE));

Route::get('/election/{electionId}', [ElectionController::class, 'getElectionDetails'])->name('get.election-details')->middleware(AdminCan::of(ElectionPermissions::VIEW));
Route::get('/{electionId}', [ElectionController::class, 'getElectionDetails'])->name('elections.show')->middleware(AdminCan::of(ElectionPermissions::VIEW));
Route::put('/{electionId}', [ElectionController::class, 'updateElection'])->name('elections.update')->middleware(AdminCan::of(ElectionPermissions::UPDATE));
Route::delete('/{electionId}', [ElectionController::class, 'deleteElection'])->name('elections.destroy')->middleware(AdminCan::of(ElectionPermissions::DELETE));
