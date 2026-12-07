<?php

use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Teacher\TeacherAssignmentPermissions;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Teacher\TeacherPreferedTeachingTimeController;

Route::post('/create', [TeacherPreferedTeachingTimeController::class, 'createInstructorAvailability'])
    ->name('instructor-availability.create')
    ->middleware(AdminCan::of(TeacherAssignmentPermissions::MANAGE));

Route::post('/{targetAvailabilityId}/{availabilityId}/create',
  [TeacherPreferedTeachingTimeController::class, 'createAvailabilityByOtherSlots']
)->name('instructor-availability.create-by-other-slots')
    ->middleware(AdminCan::of(TeacherAssignmentPermissions::MANAGE));

Route::get('/teacher/{teacherId}/availability', [TeacherPreferedTeachingTimeController::class, 'getInstructorAvailabilitesByTeacher'])
    ->name('teachers.availability.index')
    ->middleware(AdminCan::of(TeacherAssignmentPermissions::VIEW));

Route::patch('/update', [TeacherPreferedTeachingTimeController::class, 'bulkUpdateInstructorAvialabililty'])
       ->name('instructor-availability.bulk-update')
       ->middleware(AdminCan::of(TeacherAssignmentPermissions::MANAGE));

Route::get('/school-semesters/teacher/{teacherId}/specialty-preference', [TeacherPreferedTeachingTimeController::class, 'getSchoolSemestersByTeacherSpecialtyPreference'])->middleware(AdminCan::of(TeacherAssignmentPermissions::VIEW));

Route::delete('/instructor-availability/teacher/{teacherId}/availability/{availabilityId}', [TeacherPreferedTeachingTimeController::class, 'deleteAvailabilitySlots'])
    ->name('instructor-availability.delete-all-by-teacher-availability')
    ->middleware(AdminCan::of(TeacherAssignmentPermissions::MANAGE));

Route::get('/instructor-availabilities', [TeacherPreferedTeachingTimeController::class, 'getInstructorAvailabilities'])->name('instructor-availability.get')->middleware(AdminCan::of(TeacherAssignmentPermissions::VIEW));

Route::get('/instructor-availability/{availabilityId}', [TeacherPreferedTeachingTimeController::class, 'getInstructorAvailabilityDetails'])->name('instructor-availability.details')->middleware(AdminCan::of(TeacherAssignmentPermissions::VIEW));

Route::get('/instructor-availability/slots/{availabilityId}', [TeacherPreferedTeachingTimeController::class, 'getAvailabilitySlotsByTeacherAvailability'])->name('instructor-availability-slots')->middleware(AdminCan::of(TeacherAssignmentPermissions::VIEW));
