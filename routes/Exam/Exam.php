<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Exam\ExamPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Exam\ExamController;

Route::post('/', [ExamController::class, 'createExam'])
    ->name('exams.store')
    ->middleware(AdminCan::of(ExamPermissions::CREATE));

Route::get('/', [ExamController::class, 'getExams'])
    ->name('exams.index')
    ->middleware(AdminCan::of(ExamPermissions::VIEW));

// Before /{examId}. {examId} only matches a UUID, so an unknown path is a
// 404 for the route, never "Exam Not Found".
Route::get('/creation-options', [ExamController::class, 'getCreationOptions'])
    ->name('exams.creation-options')
    ->middleware(AdminCan::of(ExamPermissions::VIEW));

Route::get('/{examId}', [ExamController::class, 'getExamDetails'])
    ->name('exams.show')
    ->whereUuid('examId')
    ->middleware(AdminCan::of(ExamPermissions::VIEW));

Route::get('/related-ca/school-year/{schoolYearId}/exam-type/{examTypeId}', [ExamController::class, 'getRelatedCaExam'])
    ->name('get.relatedExams')
    ->middleware(AdminCan::of(ExamPermissions::VIEW));

Route::get('/{examId}/update-rules', [ExamController::class, 'getUpdateRules'])
    ->name('exams.update-rules')
    ->whereUuid('examId')
    ->middleware(AdminCan::of(ExamPermissions::VIEW));

Route::put('/{examId}', [ExamController::class, 'updateExam'])
    ->name('exams.update')
    ->whereUuid('examId')
    ->middleware(AdminCan::of(ExamPermissions::UPDATE));

Route::delete('/{examId}', [ExamController::class, 'deleteExam'])
    ->name('exams.destroy')
    ->whereUuid('examId')
    ->middleware(AdminCan::of(ExamPermissions::DELETE));

Route::get('/{examId}/letter-grades', [ExamController::class, 'associateWeightedMarkWithLetterGrades'])
    ->name('exams.letter-grades')
    ->whereUuid('examId')
    ->middleware(AdminCan::of(ExamPermissions::VIEW));

Route::get('/students/{studentId}/accessed-exams', [ExamController::class, 'getAccessedExams'])
    ->name('students.accessed-exams.index')
    ->middleware(AdminCan::of(ExamPermissions::VIEW));

Route::post('/{examId}/grade-scale/{gradeScaleCategoryId}', [ExamController::class, 'addExamGradeScale'])
    ->name('exams.grading-configs.store')
    ->whereUuid('examId')
    ->middleware(AdminCan::of(ExamPermissions::UPDATE));

Route::post('/bulk-delete', [ExamController::class, 'bulkDeleteExam'])
    ->name('exams.bulk-delete')
    ->middleware(AdminCan::of(ExamPermissions::DELETE));

Route::patch('/bulk-update', [ExamController::class, 'bulkUpdateExam'])
    ->name('exams.bulk-update')
    ->middleware(AdminCan::of(ExamPermissions::UPDATE));

Route::post('/bulk-add-grading-configs', [ExamController::class, 'bulkAddExamGrading'])
    ->name('exams.grading-configs.bulk-store')
    ->middleware(AdminCan::of(ExamPermissions::UPDATE));


Route::get('/student/{studentId}/exams-all', [ExamController::class, 'getAllExamsByStudentId'])->name("get.all.exams.by.studentId")->middleware(AdminCan::of(ExamPermissions::VIEW));
Route::get('/student/{studentId}/semester/{semesterId}', [ExamController::class, "getAllExamsByStudentIdSemesterId"])->name("get.exams.by.studentId.semesteId")->middleware(AdminCan::of(ExamPermissions::VIEW));
Route::get('/{examId}/grade-scale', [ExamController::class, 'getExamGradeScale'])->name('get.exams.grade-scale')
    ->whereUuid('examId')
    ->middleware(AdminCan::of(ExamPermissions::VIEW));
Route::get('/upcoming/student', [ExamController::class, 'getStudentUpcomingExams'])->name('get.student.upcoming.exams')->middleware(AdminCan::of(ExamPermissions::VIEW));
