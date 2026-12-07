<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Student\StudentPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Student\StudentController;

    Route::post('/{studentId}/deactivate', [StudentController::class, 'deactivateAccount'])
        ->name('students.deactivate')
        ->middleware(AdminCan::of(StudentPermissions::UPDATE));

    Route::post('/{studentId}/activate', [StudentController::class, 'activateAccount'])
        ->name('students.activate')
        ->middleware(AdminCan::of(StudentPermissions::UPDATE));

    Route::post('/{studentId}/dropout', [StudentController::class, 'markStudentAsDropout'])
        ->name('students.dropout')
        ->middleware(AdminCan::of(StudentPermissions::UPDATE));

    Route::get('/dropouts', [StudentController::class, 'getStudentDropoutList'])
        ->name('students.dropouts.index')
        ->middleware(AdminCan::of(StudentPermissions::VIEW));

    Route::post('/dropouts/{studentDropoutId}/reinstate', [StudentController::class, 'reinstateDropedOutStudent'])
        ->name('students.dropouts.reinstate')
        ->middleware(AdminCan::of(StudentPermissions::UPDATE));

    Route::post('/bulk-delete', [StudentController::class, 'bulkDeleteStudent'])
        ->name('students.bulk-delete')
        ->middleware(AdminCan::of(StudentPermissions::DELETE));

    Route::post('/bulk-activate', [StudentController::class, 'bulkActivateStudent'])
        ->name('students.bulk-activate')
        ->middleware(AdminCan::of(StudentPermissions::UPDATE));

    Route::post('/bulk-deactivate', [StudentController::class, 'bulkDeActivateStudent'])
        ->name('students.bulk-deactivate')
        ->middleware(AdminCan::of(StudentPermissions::UPDATE));

    Route::post('/bulk-dropout', [StudentController::class, 'bulkMarkStudentAsDropout'])
        ->name('students.bulk-dropout')
        ->middleware(AdminCan::of(StudentPermissions::UPDATE));

    Route::patch('/bulk-update', [StudentController::class, 'bulkUpdateStudent'])
        ->name('students.bulk-update')
        ->middleware(AdminCan::of(StudentPermissions::UPDATE));

    Route::get('/students', [StudentController::class, 'getStudents'])
        ->name('students.index')
        ->middleware(AdminCan::of(StudentPermissions::VIEW));

    Route::get('/{studentId}', [StudentController::class, 'getStudentDetails'])
        ->name('students.show')
        ->middleware(AdminCan::of(StudentPermissions::VIEW));

    Route::put('/{studentId}', [StudentController::class, 'updateStudent'])
        ->name('students.update')
        ->middleware(AdminCan::of(StudentPermissions::UPDATE));

    Route::delete('/{studentId}', [StudentController::class, 'deleteStudent'])
        ->name('students.destroy')
        ->middleware(AdminCan::of(StudentPermissions::DELETE));

    Route::get('/{studentId}/profile', [StudentController::class, 'getStudentProfileDetails'])->name('get.student.profile.details')->middleware(AdminCan::of(StudentPermissions::VIEW));

    Route::post('/bulk-reinstate/dropout', [StudentController::class, "bulkReinstateDropedOutStudent"])->name("Bulk.reinstate.dropdout.student")->middleware(AdminCan::of(StudentPermissions::UPDATE));

    Route::post("/import", [StudentController::class, 'importStudents'])->name("import.student")->middleware(AdminCan::of(StudentPermissions::CREATE));
