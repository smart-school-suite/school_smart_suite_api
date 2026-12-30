<?php

namespace App\Services\Resit;

use App\Models\Studentresit;

/** Keeps a student's resit of a course in step with their exam mark in it. */
class ExamResits
{
    public function __construct(private ResitFeeResolver $fees) {}

    /** @return string|null 'created', 'removed', or null when nothing changed */
    public function sync(string $schoolBranchId, string $examId, string $studentId, string $courseId, bool $failed): ?string
    {
        $resit = Studentresit::where('school_branch_id', $schoolBranchId)
            ->where('student_id', $studentId)
            ->where('exam_id', $examId)
            ->where('course_id', $courseId)
            ->first();

        if ($failed && ! $resit) {
            Studentresit::create([
                'school_branch_id' => $schoolBranchId,
                'student_id' => $studentId,
                'course_id' => $courseId,
                'exam_id' => $examId,
                // Standard or level-specific, from the resit fee settings.
                'fee' => $this->fees->feeForExam($schoolBranchId, $examId),
            ]);

            return 'created';
        }
        if (! $failed && $resit) {
            $resit->delete();

            return 'removed';
        }

        return null;
    }
}
