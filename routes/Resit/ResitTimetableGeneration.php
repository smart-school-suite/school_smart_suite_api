<?php

use App\Http\Controllers\ResitTimetable\ResitCandidateOrderController;
use App\Http\Controllers\ResitTimetable\ResitTimetableGenerationController as Resit;
use Illuminate\Support\Facades\Route;

// Automatic generation of resit timetables, following the exam timetable flow.
// Prefix: /api/v1/resit-timetable-generation

Route::get('/constraints', [Resit::class, 'getConstraints'])->name('resitTimetable.constraints');
Route::get('/resit-exam/{resitExamId}/scheduling-data', [Resit::class, 'getSchedulingData'])->name('resitTimetable.schedulingData');
Route::post('/resit-exam/{resitExamId}/course-slot-options', [Resit::class, 'getCourseSlotOptions'])->name('resitTimetable.courseSlotOptions');

Route::post('/generate', [Resit::class, 'generateTimetable'])->name('resitTimetable.generate');
Route::get('/version/{versionId}/status', [Resit::class, 'getTimetableStatus'])->name('resitTimetable.status');
Route::get('/version/{versionId}/errors', [Resit::class, 'getErrors'])->name('resitTimetable.errors');
Route::get('/version/{versionId}/slots', [Resit::class, 'getTimetableSlots'])->name('resitTimetable.slots');
Route::get('/version/{versionId}/payload', [Resit::class, 'getTimetableRequestPayload'])->name('resitTimetable.payload');
Route::get('/version/{versionId}/raw-diagnostics', [Resit::class, 'getRawDiagnostics'])->name('resitTimetable.rawDiagnostics');
Route::get('/version/{versionId}/solutions', [Resit::class, 'getTimetableSolutions'])->name('resitTimetable.solutions');
Route::post('/version/{versionId}/solutions/apply', [Resit::class, 'applySolutions'])->name('resitTimetable.solutions.apply');
Route::post('/version/{versionId}/activate', [Resit::class, 'activateTimetableVersion'])->name('resitTimetable.version.activate');
Route::get('/version/{versionId}/activation-check', [Resit::class, 'checkTimetableActivation'])->name('resitTimetable.version.activationCheck');
// Each version keeps its own constraint settings.
Route::get('/version/{versionId}/settings', [Resit::class, 'getVersionSettings'])->name('resitTimetable.version.settings');
Route::put('/version/{versionId}/settings', [Resit::class, 'saveVersionSettings'])->name('resitTimetable.version.settings.save');
Route::delete('/version/{versionId}', [Resit::class, 'deleteVersion'])->name('resitTimetable.version.delete');
Route::post('/version', [Resit::class, 'createVersion'])->name('resitTimetable.version.create');
Route::get('/resit-exam/{resitExamId}/versions', [Resit::class, 'getVersions'])->name('resitTimetable.versions');
Route::get('/resit-exam/{resitExamId}/active-timetable', [Resit::class, 'getActiveTimetable'])->name('resitTimetable.active.get');

Route::post('/invigilators/assign', [Resit::class, 'assignInvigilators'])->name('resitTimetable.invigilators.assign');
Route::post('/invigilators/remove', [Resit::class, 'removeInvigilators'])->name('resitTimetable.invigilators.remove');
Route::get('/resit-exam/{resitExamId}/invigilators', [Resit::class, 'getInvigilators'])->name('resitTimetable.invigilators');
Route::get('/resit-exam/{resitExamId}/invigilators/potential', [Resit::class, 'getPotentialInvigilators'])->name('resitTimetable.invigilators.potential');

// Which resit students sit in which hall: the order they fill each paper's halls in.
Route::get('/candidate-order/resit-exams', [ResitCandidateOrderController::class, 'resitExams'])->name('resitTimetable.candidateOrder.resitExams');
Route::get('/candidate-order/sheets', [ResitCandidateOrderController::class, 'sheets'])->name('resitTimetable.candidateOrder.sheets');
Route::get('/candidate-order/resit-exam/{resitExamId}', [ResitCandidateOrderController::class, 'show'])->name('resitTimetable.candidateOrder.show');
Route::post('/candidate-order/resit-exam/{resitExamId}', [ResitCandidateOrderController::class, 'configure'])->name('resitTimetable.candidateOrder.configure');
Route::delete('/candidate-order/resit-exam/{resitExamId}', [ResitCandidateOrderController::class, 'reset'])->name('resitTimetable.candidateOrder.reset');
