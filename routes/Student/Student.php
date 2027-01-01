<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Student\StudentController;
use App\Http\Controllers\Student\StudentEnrollmentController;
use App\Http\Middleware\SchoolAdminAccountControl\CheckSchoolAdminAccountStatus;

// Changing students (update, delete, activate, dropout, import) is a school
// admin action: every write here refuses any other token, a student's own
// included. Reads stay as they were: the student app reads
// GET /{studentId}/profile with the student's token.

    Route::post('/{studentId}/deactivate', [StudentController::class, 'deactivateAccount'])
        ->middleware(CheckSchoolAdminAccountStatus::class)
        ->name('students.deactivate');

    Route::post('/{studentId}/activate', [StudentController::class, 'activateAccount'])
        ->middleware(CheckSchoolAdminAccountStatus::class)
        ->name('students.activate');

    Route::post('/{studentId}/dropout', [StudentController::class, 'markStudentAsDropout'])
        ->middleware(CheckSchoolAdminAccountStatus::class)
        ->name('students.dropout');

    Route::get('/dropouts', [StudentController::class, 'getStudentDropoutList'])
        ->name('students.dropouts.index');

    Route::post('/dropouts/{studentDropoutId}/reinstate', [StudentController::class, 'reinstateDropedOutStudent'])
        ->middleware(CheckSchoolAdminAccountStatus::class)
        ->name('students.dropouts.reinstate');

    Route::post('/bulk-delete', [StudentController::class, 'bulkDeleteStudent'])
        ->middleware(CheckSchoolAdminAccountStatus::class)
        ->name('students.bulk-delete');

    Route::post('/delete-check', [StudentController::class, 'checkDeletion'])
        ->middleware(CheckSchoolAdminAccountStatus::class)
        ->name('students.delete-check');

    Route::post('/bulk-activate', [StudentController::class, 'bulkActivateStudent'])
        ->middleware(CheckSchoolAdminAccountStatus::class)
        ->name('students.bulk-activate');

    Route::post('/bulk-deactivate', [StudentController::class, 'bulkDeActivateStudent'])
        ->middleware(CheckSchoolAdminAccountStatus::class)
        ->name('students.bulk-deactivate');

    Route::post('/bulk-dropout', [StudentController::class, 'bulkMarkStudentAsDropout'])
        ->middleware(CheckSchoolAdminAccountStatus::class)
        ->name('students.bulk-dropout');

    Route::patch('/bulk-update', [StudentController::class, 'bulkUpdateStudent'])
        ->middleware(CheckSchoolAdminAccountStatus::class)
        ->name('students.bulk-update');

    Route::get('/creation-options', [StudentController::class, 'getCreationOptions'])
        ->name('students.creation-options');

    Route::get('/students', [StudentController::class, 'getStudents'])
        ->name('students.index');

    // Enrolment history: a school admin for a student of their branch, or the student for themselves.
    Route::get('/{studentId}/enrollments', [StudentEnrollmentController::class, 'index'])
        ->name('students.enrollments.index');

    Route::get('/{studentId}/transfer-options', [StudentEnrollmentController::class, 'transferOptions'])
        ->middleware(CheckSchoolAdminAccountStatus::class)
        ->name('students.transfer.options');

    Route::post('/{studentId}/transfer', [StudentEnrollmentController::class, 'transfer'])
        ->middleware(CheckSchoolAdminAccountStatus::class)
        ->name('students.transfer');

    Route::get('/{studentId}', [StudentController::class, 'getStudentDetails'])
        ->name('students.show');

    Route::put('/{studentId}', [StudentController::class, 'updateStudent'])
        ->middleware(CheckSchoolAdminAccountStatus::class)
        ->name('students.update');

    Route::delete('/{studentId}', [StudentController::class, 'deleteStudent'])
        ->middleware(CheckSchoolAdminAccountStatus::class)
        ->name('students.destroy');

    Route::get('/{studentId}/profile', [StudentController::class, 'getStudentProfileDetails'])->name('get.student.profile.details');

    Route::post('/bulk-reinstate/dropout', [StudentController::class, "bulkReinstateDropedOutStudent"])
        ->middleware(CheckSchoolAdminAccountStatus::class)
        ->name("Bulk.reinstate.dropdout.student");

    Route::post("/import", [StudentController::class, 'importStudents'])
        ->middleware(CheckSchoolAdminAccountStatus::class)
        ->name("import.student");
