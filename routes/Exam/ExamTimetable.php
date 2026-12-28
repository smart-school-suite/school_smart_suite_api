<?php

use App\Http\Controllers\Exam\StudentExamTimetableController;
use App\Http\Controllers\ExamTimetable\ExamCandidateOrderController;
use App\Http\Controllers\ExamEvaluation\ExamEvaluationController;
use App\Http\Controllers\ExamTimetable\ExamTimetableGenerationController;
use App\Http\Controllers\Teacher\TeacherAppController;
use Illuminate\Support\Facades\Route;

// Registered before GET /{examId}, which would otherwise catch them.
// Which candidates sit in which hall: the order an exam's candidates fill its halls in.
Route::get('/candidate-order/exams', [ExamCandidateOrderController::class, 'exams'])->name('examTimetable.candidateOrder.exams');
Route::get('/candidate-order/sheets', [ExamCandidateOrderController::class, 'sheets'])->name('examTimetable.candidateOrder.sheets');
Route::get('/candidate-order/exam/{examId}', [ExamCandidateOrderController::class, 'show'])->name('examTimetable.candidateOrder.show');
Route::post('/candidate-order/exam/{examId}', [ExamCandidateOrderController::class, 'configure'])->name('examTimetable.candidateOrder.configure');
Route::delete('/candidate-order/exam/{examId}', [ExamCandidateOrderController::class, 'reset'])->name('examTimetable.candidateOrder.reset');
Route::get('/constraints', [ExamTimetableGenerationController::class, 'getConstraints'])->name('examTimetable.constraints');
Route::get('/exam/{examId}/scheduling-data', [ExamTimetableGenerationController::class, 'getSchedulingData'])->name('examTimetable.schedulingData');
// The times a course's exam can be requested at, checked for halls and invigilators as generation would.
Route::post('/exam/{examId}/course-slot-options', [ExamTimetableGenerationController::class, 'getCourseSlotOptions'])->name('examTimetable.courseSlotOptions');

Route::post('/exam/{examId}/timetable', [ExamEvaluationController::class, 'createTimetable'])
    ->name('exams.timetable.store');

Route::patch('/exam-timetable', [ExamEvaluationController::class, 'updateTimetable'])
    ->name('exam-timetable.update');

Route::middleware(['permission:schoolAdmin.exam.timetable.view'])->get('/{examId}', [ExamEvaluationController::class, 'generateExamTimetable'])
    ->name('generate-exam-timetable.index');

Route::middleware(['permission:schoolAdmin.exam.timetable.course.data'])->get('/exams/{examId}/timetable/data', [ExamEvaluationController::class, 'prepareExamTimeTableData'])
    ->name('exams.timetable.data');

Route::middleware(['permission:schoolAdmin.exam.timetable.delete'])->delete('/entry/{entryId}', [ExamEvaluationController::class, 'deleteTimetableEntry'])
    ->name('exam-timetable.entries.destroy');

Route::middleware(['permission:schoolAdmin.exam.timetable.delete'])->delete('/exam/{examId}/timetable', [ExamEvaluationController::class, 'deleteTimetable'])
    ->name('exams.timetable.destroy');

// A student's own exam timetables (the student app).
Route::get('/student/{studentId}/exam/{examId}/timetable', [StudentExamTimetableController::class, 'show'])->name('get.exam-timetable.studentid.examid');
Route::get('/student/{studentId}/resit/{resitExamId}/timetable', [StudentExamTimetableController::class, 'resit'])->name('exam-timetable.student.resit');
Route::get('/student/{studentId}/current', [StudentExamTimetableController::class, 'current'])->name('exam-timetable.student.current');

// The signed-in teacher's exam timetables (the teacher app).
Route::get('/teacher/exam/{examId}/timetable', [TeacherAppController::class, 'examTimetable'])->name('exam-timetable.teacher.exam');
Route::get('/teacher/resit/{resitExamId}/timetable', [TeacherAppController::class, 'resitTimetable'])->name('exam-timetable.teacher.resit');

// Automatic generation, following the semester timetable flow.
Route::post('/generate', [ExamTimetableGenerationController::class, 'generateTimetable'])->name('examTimetable.generate');
Route::get('/version/{versionId}/status', [ExamTimetableGenerationController::class, 'getTimetableStatus'])->name('examTimetable.status');
Route::get('/version/{versionId}/errors', [ExamTimetableGenerationController::class, 'getErrors'])->name('examTimetable.errors');
Route::get('/version/{versionId}/slots', [ExamTimetableGenerationController::class, 'getTimetableSlots'])->name('examTimetable.slots');
Route::get('/version/{versionId}/payload', [ExamTimetableGenerationController::class, 'getTimetableRequestPayload'])->name('examTimetable.payload');
Route::get('/version/{versionId}/raw-diagnostics', [ExamTimetableGenerationController::class, 'getRawDiagnostics'])->name('examTimetable.rawDiagnostics');
Route::get('/version/{versionId}/solutions', [ExamTimetableGenerationController::class, 'getTimetableSolutions'])->name('examTimetable.solutions');
Route::post('/version/{versionId}/solutions/apply', [ExamTimetableGenerationController::class, 'applySolutions'])->name('examTimetable.solutions.apply');
Route::post('/version/{versionId}/activate', [ExamTimetableGenerationController::class, 'activateTimetableVersion'])->name('examTimetable.version.activate');
Route::get('/version/{versionId}/activation-check', [ExamTimetableGenerationController::class, 'checkTimetableActivation'])->name('examTimetable.version.activationCheck');
Route::get('/exam/{examId}/active-timetable', [ExamTimetableGenerationController::class, 'getActiveTimetable'])->name('examTimetable.active.get');
