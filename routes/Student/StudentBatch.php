<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Student\StudentBatchPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\StudentBatch\StudentBatchController;

    Route::post('/', [StudentBatchController::class, 'createStudentBatch'])
        ->name('student-batches.store')
        ->middleware(AdminCan::of(StudentBatchPermissions::CREATE));

    Route::get('/', [StudentBatchController::class, 'getStudentBatch'])
        ->name('student-batches.index')
        ->middleware(AdminCan::of(StudentBatchPermissions::VIEW));

    Route::put('/{batchId}', [StudentBatchController::class, 'updateStudentBatch'])
        ->name('student-batches.update')
        ->middleware(AdminCan::of(StudentBatchPermissions::UPDATE));


    Route::delete('/{batchId}', [StudentBatchController::class, 'deleteStudentBatch'])
        ->name('student-batches.destroy')
        ->middleware(AdminCan::of(StudentBatchPermissions::DELETE));

    Route::post('/{batchId}/activate', [StudentBatchController::class, 'activateStudentBatch'])
        ->name('student-batches.activate')
        ->middleware(AdminCan::of(StudentBatchPermissions::UPDATE));

    Route::post('/{batchId}/deactivate', [StudentBatchController::class, 'deactivateStudentBatch'])
        ->name('student-batches.deactivate')
        ->middleware(AdminCan::of(StudentBatchPermissions::UPDATE));

    Route::post('/assign-graduation-dates', [StudentBatchController::class, 'assignGradDatesBySpecialty'])
        ->name('student-batches.assign-graduation-dates')
        ->middleware(AdminCan::of(StudentBatchPermissions::UPDATE));

    Route::post('/bulk-delete', [StudentBatchController::class, 'bulkDeleteStudentBatch'])
        ->name('student-batches.bulk-delete')
        ->middleware(AdminCan::of(StudentBatchPermissions::DELETE));

    Route::post('/bulk-activate', [StudentBatchController::class, 'bulkActivateStudentBatch'])
        ->name('student-batches.bulk-activate')
        ->middleware(AdminCan::of(StudentBatchPermissions::UPDATE));

    Route::post('/bulk-deactivate', [StudentBatchController::class, 'bulkDeactivateStudentBatch'])
        ->name('student-batches.bulk-deactivate')
        ->middleware(AdminCan::of(StudentBatchPermissions::UPDATE));

    Route::patch('/bulk-update', [StudentBatchController::class, 'bulkUpdateStudentBatch'])
        ->name('student-batches.bulk-update')
        ->middleware(AdminCan::of(StudentBatchPermissions::UPDATE));

    Route::get('/details/{batchId}', [StudentBatchcontroller::class, 'getStudentBatchDetails'])->name("get.student.batch.details")->middleware(AdminCan::of(StudentBatchPermissions::VIEW));
Route::post("/import", [StudentBatchController::class, "importStudentBatches"])->name("import.studentBatch")->middleware(AdminCan::of(StudentBatchPermissions::CREATE));
