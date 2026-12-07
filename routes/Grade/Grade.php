<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\GradeScale\GradeScalePermissions;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\GradeScale\SchoolGradeScaleController;
use App\Http\Controllers\Exam\ExamGradeController;

Route::post('/exam-grades', [SchoolGradeScaleController::class, 'createExamGrades'])
    ->name('exam-grades.store')
    ->middleware(AdminCan::of(GradeScalePermissions::CREATE));

Route::get('/exam-grades', [SchoolGradeScaleController::class, 'getAllGrades'])
    ->name('exam-grades.index')
    ->middleware(AdminCan::of(GradeScalePermissions::VIEW));

Route::put('/exam-grades/{gradeId}', [SchoolGradeScaleController::class, 'update_grades_scoped'])
    ->name('exam-grades.update')
    ->middleware(AdminCan::of(GradeScalePermissions::UPDATE));

Route::delete('/exams/{examId}/grades', [SchoolGradeScaleController::class, 'deleteGrades'])
    ->name('exams.grades.destroy')
    ->middleware(AdminCan::of(GradeScalePermissions::DELETE));

Route::get('/exams/{examId}/related-exams', [SchoolGradeScaleController::class, 'getRelatedExams'])
    ->name('exams.related-exams')
    ->middleware(AdminCan::of(GradeScalePermissions::VIEW));

Route::get('/exams/{examId}/grades-config', [SchoolGradeScaleController::class, 'getGradesConfigByExam'])
    ->name('exams.grades-config')
    ->middleware(AdminCan::of(GradeScalePermissions::VIEW));

Route::get('/exams/{examId}/config-data', [SchoolGradeScaleController::class, 'getExamConfigData'])
    ->name('exams.config-data')
    ->middleware(AdminCan::of(GradeScalePermissions::VIEW));

Route::post('/exams/bulk-delete-grades', [SchoolGradeScaleController::class, 'bulkDeleteGrades'])
    ->name('exams.grades.bulk-delete')
    ->middleware(AdminCan::of(GradeScalePermissions::DELETE));


Route::post('/grade-configs/{configId}/target-configs/{targetConfigId}/grades', [SchoolGradeScaleController::class, 'createGradesByOtherGrades'])
    ->name('grade-configs.target-configs.grades.store')
    ->middleware(AdminCan::of(GradeScalePermissions::CREATE));

Route::delete('/grade-config/delete/{configId}', [SchoolGradeScaleController::class, 'deleteGradeConfig'])->name('delete-grades-configuration')->middleware(AdminCan::of(GradeScalePermissions::DELETE));
Route::get('/grades-config/details/{configId}', [SchoolGradeScaleController::class, 'getGradeConfigDetails'])->name('get-grades-configuration-details')->middleware(AdminCan::of(GradeScalePermissions::VIEW));

Route::patch('/exam-grades/update', [ExamGradeController::class, 'updateExamGrades'])->name('update.exam.grades')->middleware(AdminCan::of(GradeScalePermissions::UPDATE));

Route::post('/bulk/create', [ExamGradeController::class, 'bulkCreateExamGrades'])->name('bulk.create.grades.config')->middleware(AdminCan::of(GradeScalePermissions::CREATE));

Route::post('/bulk/delete', [ExamGradeController::class, 'bulkDeleteGradesByGradeConfig'])->name('bulk.Delete.Grades.by.Grade.Category.Config')->middleware(AdminCan::of(GradeScalePermissions::DELETE));

Route::post('/bulk/create/grade-category', [ExamGradeController::class, 'bulkConfigureByOtherGradeConfig'])->name('bulk.configure.by.grade.category')->middleware(AdminCan::of(GradeScalePermissions::CREATE));
