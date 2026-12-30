<?php

namespace App\Support\Deletion;

use App\Models\ExamTimetable\ExamTimetableSlot;
use App\Models\Resitexamtimetable;
use App\Models\Teacher;
use App\Services\SemesterTimetable\Support\ActiveCommitments;
use Illuminate\Support\Facades\DB;

/**
 * What keeps each kind of record from being deleted. Each check refuses
 * (409) with the records that still depend on it; the database would
 * otherwise either refuse with a bare error or, where it cascades, silently
 * delete students, timetables or results along with it.
 */
class DeletionChecks
{
    public static function academicYear(): void
    {
        DeletionGuard::refuse(
            'Academic years cannot be deleted.',
            'Academic Years Are Kept',
            "An academic year holds the school's exams, fees, results and student records for that year, so it is kept even after it ends. Edit its dates if it was set up wrongly."
        );
    }

    public static function semester(): void
    {
        DeletionGuard::refuse(
            'Semesters cannot be deleted.',
            'Semesters Are Kept',
            'A semester holds its timetable, courses, exams and results, so it is kept even after it ends. Edit its dates if it was set up wrongly.'
        );
    }

    public static function department(object $department): void
    {
        DeletionGuard::refuseIfUsed($department->department_name ?? 'This department', [
            'specialty' => DeletionGuard::countWhere('specialties', 'department_id', $department->id),
        ], 'Deleting it would also delete its specialties and their students. Move or delete the specialties first.');
    }

    public static function specialty(object $specialty): void
    {
        $id = $specialty->id;
        DeletionGuard::refuseIfUsed($specialty->specialty_name ?? 'This specialty', [
            'student' => DeletionGuard::countWhere('students', 'specialty_id', $id),
            'semester' => DeletionGuard::countWhere('school_semesters', 'specialty_id', $id),
            'tuition fee' => DeletionGuard::countWhere('tuition_fees', 'specialty_id', $id),
            'registration fee' => DeletionGuard::countWhere('registration_fees', 'specialty_id', $id),
            'additional fee' => DeletionGuard::countWhere('additional_fees', 'specialty_id', $id),
            'student result' => DeletionGuard::countWhere('student_results', 'specialty_id', $id),
        ], 'Deactivate it instead to stop using it.');
    }

    public static function course(object $course): void
    {
        $id = $course->id;
        DeletionGuard::refuseIfUsed($course->course_title ?? 'This course', [
            'exam score' => DeletionGuard::countWhere('exam_scores', 'course_id', $id),
            'resit' => DeletionGuard::countWhere('student_resits', 'course_id', $id),
            'exam timetable slot' => DeletionGuard::countWhere('exam_timetable_slots', 'course_id', $id),
            'resit timetable slot' => DeletionGuard::countWhere('resit_exam_timetable_slots', 'course_id', $id),
            'class timetable slot' => DeletionGuard::countWhere('timetable_slots', 'course_id', $id),
            // Until their files are gone too: deleting the course would forget where they are.
            'learning material' => DB::table('course_materials')->where('course_id', $id)->whereNull('file_deleted_at')->count(),
        ], 'Deactivate it instead to stop using it.');
    }

    public static function hall(object $hall): void
    {
        $id = $hall->id;
        DeletionGuard::refuseIfUsed($hall->name ?? 'This hall', [
            'exam session' => DeletionGuard::countWhere('exam_session_halls', 'hall_id', $id),
            'resit session' => DeletionGuard::countWhere('resit_session_halls', 'hall_id', $id),
            'class timetable slot' => DeletionGuard::countWhere('timetable_slots', 'hall_id', $id),
            'joint course slot' => DeletionGuard::countWhere('joint_course_slots', 'hall_id', $id),
        ], 'Deactivate it instead to stop using it.');
    }

    /**
     * Taking a teacher out of a branch. Only what is still ahead stands in the
     * way: the timetables of running semesters and sessions they are yet to
     * supervise. What is past stays in the branch's records either way.
     */
    public static function teacherInBranch(object $teacher, string $branchId): void
    {
        $name = $teacher->name ?: trim(($teacher->first_name ?? '') . ' ' . ($teacher->last_name ?? ''));
        $commitments = app(ActiveCommitments::class);
        $supervises = fn($query) => $query->where('actorable_type', Teacher::class)->where('actorable_id', $teacher->id);

        DeletionGuard::refuseIfUsed($name ?: 'This teacher', [
            'class timetable slot' => $commitments->timetableLessons($branchId, teacherIds: [$teacher->id])->count(),
            'joint course slot' => $commitments->jointCourseSlots($branchId, teacherIds: [$teacher->id])->count(),
            'exam session' => ExamTimetableSlot::where('school_branch_id', $branchId)
                ->whereDate('date', '>=', now()->toDateString())
                ->whereHas('examSessionInvig.invigilator', $supervises)
                ->count(),
            'resit session' => Resitexamtimetable::where('school_branch_id', $branchId)
                ->whereDate('date', '>=', now()->toDateString())
                ->whereHas('sessionInvigilators.invigilator', $supervises)
                ->count(),
        ], 'Remove them from the timetables first, or deactivate their account.');
    }

    public static function studentBatch(object $batch): void
    {
        $id = $batch->id;
        DeletionGuard::refuseIfUsed($batch->name ?? 'This batch', [
            'student' => DeletionGuard::countWhere('students', 'student_batch_id', $id),
            'semester' => DeletionGuard::countWhere('school_semesters', 'student_batch_id', $id),
            'student result' => DeletionGuard::countWhere('student_results', 'student_batch_id', $id),
        ], 'Deactivate it instead to stop using it.');
    }

    public static function registrationFee(object $fee): void
    {
        DeletionGuard::refuseIfUsed('This registration fee', [
            'payment' => DeletionGuard::countWhere('registration_fee_transactions', 'registrationfee_id', $fee->id),
        ], 'Reverse its payments first.');
    }
}
