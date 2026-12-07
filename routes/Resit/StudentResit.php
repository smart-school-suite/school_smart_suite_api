<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Resit\ResitPermissions;
use App\Constant\Authorization\Permissions\Resit\ResitScorePermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Resit\ResitController;
use App\Http\Controllers\ResitEvaluation\ResitEvaluationController;

 Route::get('/students/{studentId}/resits', [ResitController::class, 'getResitByStudent'])
 ->name('students.resits.index')
 ->middleware(AdminCan::of(ResitPermissions::VIEW));

Route::put('/resits/{resitId}/status', [ResitController::class, 'update_exam_status'])
 ->name('resits.status.update')
 ->middleware(AdminCan::of(ResitPermissions::UPDATE));

Route::put('/resits/{resitId}', [ResitController::class, 'updateResit'])
 ->name('resits.update')
 ->middleware(AdminCan::of(ResitPermissions::UPDATE));

Route::delete('/resits/{resitId}', [ResitController::class, 'deleteResit'])
 ->name('resits.destroy')
 ->middleware(AdminCan::of(ResitPermissions::DELETE));

Route::get('/student-resits', [ResitController::class, 'getAllResits'])
 ->name('student-resits.index')
 ->middleware(AdminCan::of(ResitPermissions::VIEW));

Route::get('/resits/{resitId}', [ResitController::class, 'getResitDetails'])
 ->name('resits.show')
 ->middleware(AdminCan::of(ResitPermissions::VIEW));

Route::post('/candidates/{candidateId}/resit-results', [ResitEvaluationController::class, 'submitResitScores'])
 ->name('candidates.resit-results.store')
 ->middleware(AdminCan::of(ResitScorePermissions::CREATE));

Route::put('/student-resits/{candidateId}', [ResitEvaluationController::class, 'updateResitScores'])
->name('student-resits.update-scores')
->middleware(AdminCan::of(ResitScorePermissions::UPDATE));

Route::delete('/student-resits/bulk-delete', [ResitController::class, 'bulkDeleteStudentResit'])
->name('student-resits.bulk-delete')
->middleware(AdminCan::of(ResitPermissions::DELETE));


Route::put('/student-resits/bulk-update', [ResitController::class, 'bulkUpdateStudentResit'])
->name('student-resits.bulk-update')
->middleware(AdminCan::of(ResitPermissions::UPDATE));


Route::get('/resit-exams/{resitExamId}/candidates/{candidateId}/evaluation-data', [ResitController::class, 'getPreparedResitEvaluationData'])
->name('resit-exams.candidates.evaluation-data')
->middleware(AdminCan::of(ResitScorePermissions::VIEW));

Route::get('/resit-exams/{resitExamId}/eligible-students', [ResitController::class, 'getAllEligableStudentByExam'])
->name('resit-exams.eligible-students')
->middleware(AdminCan::of(ResitPermissions::VIEW));


Route::get('/students/{studentId}/eligible-resit-exams', [ResitController::class, 'getEligableResitExamByStudent'])
->name('students.eligible-resit-exams')
->middleware(AdminCan::of(ResitPermissions::VIEW));

Route::get('resit-scores/candidate/{candidateId}', [ResitController::class, "getResitScoresByCandidate"])->name("get.resit.scores.by.candidate")->middleware(AdminCan::of(ResitScorePermissions::VIEW));

Route::get("student/{studentId}/resits", [ResitController::class, "getResitStudentId"])->name("get.student.resits")->middleware(AdminCan::of(ResitPermissions::VIEW));
Route::get("student/{studentId}/semester/{semesterId}/resits", [ResitController::class, "getResitStudentIdSemesterId"])->name("get.student.resit.by.semester")->middleware(AdminCan::of(ResitPermissions::VIEW));
Route::get("/student/{studentId}/carry-overs", [ResitController::class, "getResitStudentIdCarryOver"])->name("get.student.carryovers")->middleware(AdminCan::of(ResitPermissions::VIEW));
