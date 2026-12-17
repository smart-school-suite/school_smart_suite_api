<?php

namespace App\Services\RegistrationFee;

use App\Models\AcademicYear\SchoolAcademicYear;
use App\Models\RegistrationFee;
use App\Models\Specialty;
use App\Models\Student;

/**
 * Generates a student's registration fee record from the registration fee
 * configured on their specialty. Idempotent: a student already holding a
 * registration fee record for the specialty is not billed again.
 */
class RegistrationFeeGenerationService
{
    public function generate(Student $student, Specialty $specialty): RegistrationFee
    {
        $academicYearId = $this->academicYearId($student, $specialty);

        $fee = RegistrationFee::firstOrCreate(
            [
                'school_branch_id' => $student->school_branch_id,
                'student_id' => $student->id,
                'specialty_id' => $specialty->id,
            ],
            [
                'amount' => $specialty->registration_fee,
                'status' => RegistrationFee::STATUS_UNPAID,
                'school_academic_year_id' => $academicYearId,
            ]
        );

        if (!$fee->school_academic_year_id && $academicYearId) {
            $fee->update(['school_academic_year_id' => $academicYearId]);
        }

        return $fee;
    }

    /**
     * The academic year the fee is for: the latest one of the specialty that
     * has not ended (the one the student is admitted or promoted into).
     */
    private function academicYearId(Student $student, Specialty $specialty): ?string
    {
        return SchoolAcademicYear::where('school_branch_id', $student->school_branch_id)
            ->where('specialty_id', $specialty->id)
            ->whereDate('end_date', '>=', now()->toDateString())
            ->orderByDesc('start_date')
            ->orderByDesc('created_at')
            ->value('id');
    }
}
