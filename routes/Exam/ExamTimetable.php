<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Exam\ExamTimetablePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ExamEvaluation\ExamEvaluationController;
use App\Http\Controllers\ExamTimetable\ExamTimetableGenerationController;

// Registered before GET /{examId}, which would otherwise catch them.
Route::get('/constraints', [ExamTimetableGenerationController::class, 'getConstraints'])->name('examTimetable.constraints')->middleware(AdminCan::of(ExamTimetablePermissions::VIEW));
Route::get('/exam/{examId}/scheduling-data', [ExamTimetableGenerationController::class, 'getSchedulingData'])->name('examTimetable.schedulingData')->middleware(AdminCan::of(ExamTimetablePermissions::VIEW));

Route::post('/exam/{examId}/timetable', [ExamEvaluationController::class, 'createTimetable'])
    ->name('exams.timetable.store')
    ->middleware(AdminCan::of(ExamTimetablePermissions::CREATE));

Route::patch('/exam-timetable', [ExamEvaluationController::class, 'updateTimetable'])
    ->name('exam-timetable.update')
    ->middleware(AdminCan::of(ExamTimetablePermissions::UPDATE));

Route::get('/{examId}', [ExamEvaluationController::class, 'generateExamTimetable'])
    ->name('generate-exam-timetable.index')
    ->middleware(AdminCan::of(ExamTimetablePermissions::VIEW));

Route::get('/exams/{examId}/timetable/data', [ExamEvaluationController::class, 'prepareExamTimeTableData'])
    ->name('exams.timetable.data')
    ->middleware(AdminCan::of(ExamTimetablePermissions::VIEW));

Route::delete('/entry/{entryId}', [ExamEvaluationController::class, 'deleteTimetableEntry'])
    ->name('exam-timetable.entries.destroy')
    ->middleware(AdminCan::of(ExamTimetablePermissions::DELETE));

Route::delete('/exam/{examId}/timetable', [ExamEvaluationController::class, 'deleteTimetable'])
    ->name('exams.timetable.destroy')
    ->middleware(AdminCan::of(ExamTimetablePermissions::DELETE));

Route::get('/student/{studentId}/exam/{examId}/timetable', [ExamEvaluationController::class, 'getExamTimetableStudentIdExamId'])->name('get.exam-timetable.studentid.examid')->middleware(AdminCan::of(ExamTimetablePermissions::VIEW));

// Automatic generation, following the semester timetable flow.
Route::post('/generate', [ExamTimetableGenerationController::class, 'generateTimetable'])->name('examTimetable.generate')->middleware(AdminCan::of(ExamTimetablePermissions::CREATE));
Route::get('/version/{versionId}/status', [ExamTimetableGenerationController::class, 'getTimetableStatus'])->name('examTimetable.status')->middleware(AdminCan::of(ExamTimetablePermissions::VIEW));
Route::get('/version/{versionId}/errors', [ExamTimetableGenerationController::class, 'getErrors'])->name('examTimetable.errors')->middleware(AdminCan::of(ExamTimetablePermissions::VIEW));
Route::get('/version/{versionId}/slots', [ExamTimetableGenerationController::class, 'getTimetableSlots'])->name('examTimetable.slots')->middleware(AdminCan::of(ExamTimetablePermissions::VIEW));
Route::get('/version/{versionId}/payload', [ExamTimetableGenerationController::class, 'getTimetableRequestPayload'])->name('examTimetable.payload')->middleware(AdminCan::of(ExamTimetablePermissions::VIEW));
Route::get('/version/{versionId}/raw-diagnostics', [ExamTimetableGenerationController::class, 'getRawDiagnostics'])->name('examTimetable.rawDiagnostics')->middleware(AdminCan::of(ExamTimetablePermissions::VIEW));
Route::get('/version/{versionId}/solutions', [ExamTimetableGenerationController::class, 'getTimetableSolutions'])->name('examTimetable.solutions')->middleware(AdminCan::of(ExamTimetablePermissions::VIEW));
Route::post('/version/{versionId}/solutions/apply', [ExamTimetableGenerationController::class, 'applySolutions'])->name('examTimetable.solutions.apply')->middleware(AdminCan::of(ExamTimetablePermissions::UPDATE));
Route::post('/version/{versionId}/activate', [ExamTimetableGenerationController::class, 'activateTimetableVersion'])->name('examTimetable.version.activate')->middleware(AdminCan::of(ExamTimetablePermissions::UPDATE));
Route::get('/version/{versionId}/activation-check', [ExamTimetableGenerationController::class, 'checkTimetableActivation'])->name('examTimetable.version.activationCheck')->middleware(AdminCan::of(ExamTimetablePermissions::VIEW));
Route::get('/exam/{examId}/active-timetable', [ExamTimetableGenerationController::class, 'getActiveTimetable'])->name('examTimetable.active.get')->middleware(AdminCan::of(ExamTimetablePermissions::VIEW));
