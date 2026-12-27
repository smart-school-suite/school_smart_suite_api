<?php

namespace App\Services\Resit;

use App\Models\Grades;
use App\Models\ResitMarks;
use App\Models\ResitCandidates;
use App\Models\ResitExam;
use App\Models\Resitexamtimetable;
use App\Services\ApiResponseService;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Exception;
use Throwable;
use App\Models\Studentresit;
use App\Models\Student;
use App\Exceptions\AppException;

class ResitService
{
    public function updateStudentResit(array $data, object $currentSchool, string $studentResitId, object $authAdmin)
    {
        $studentResitExists = Studentresit::where("school_branch_id", $currentSchool->id)->find($studentResitId);
        if (!$studentResitExists) {
            return ApiResponseService::error("Student Resit Not found", null, 404);
        }
        $filteredData = array_filter($data);
        $studentResitExists->update($filteredData);
        return $studentResitExists;
    }
    public function deleteStudentResit(string $studentResitId, object $currentSchool, object $authAdmin)
    {
        $studentResitExists = Studentresit::where("school_branch_id", $currentSchool->id)->find($studentResitId);
        if (!$studentResitExists) {
            return ApiResponseService::error("Student Resit Not found", null, 404);
        }
        $studentResitExists->delete();
        return $studentResitExists;
    }
    public function getResitableCourses(object $currentSchool)
    {
        try {
            $resitableCourses = Studentresit::where('school_branch_id', $currentSchool->id)
                ->whereNull('deleted_at')
                ->withSum('studentResitTransactions as amount_paid_sum', 'amount')
                ->withCount('resitMark')
                ->with([
                    'exam.schoolYear.specialty.level',
                    'courses',
                    'student.currentAvatar',
                    'exam.examType.semesters',
                    'exam.schoolYear.systemAcademicYear'
                ])
                ->get();

            return $resitableCourses;
        } catch (AppException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new AppException(
                "An unexpected error occurred while retrieving the list of resitable courses.",
                500,
                "Internal Server Error",
                "A server-side issue prevented the resitable courses from being retrieved successfully.",
                null
            );
        }
    }
    /**
     * A student's resit for the details drawer: the student, the course and
     * the exam they are resitting it from, the fee with what has been paid,
     * and the latest resit score.
     */
    /** What the student app and the admin pages need to know about a resit. */
    private const RESIT_RELATIONS = [
        'courses',
        'student',
        'exam.examType.semesters',
        'exam.schoolYear.specialty.level',
        'exam.schoolYear.systemAcademicYear',
        'studentResitTransactions',
        'resitMark.grade.grade',
    ];

    public function getStudentResitDetails($currentSchool, $studentResitId, ?object $authUser = null)
    {
        // The resit has no level or specialty of its own; both come from the exam's academic year.
        $resit = Studentresit::where('school_branch_id', $currentSchool->id)
            ->with(self::RESIT_RELATIONS)
            ->find($studentResitId);

        // A student may only open their own resits; anyone else's reads as missing.
        $notTheirs = $authUser instanceof Student && $resit && $resit->student_id !== $authUser->id;

        if (!$resit || $notTheirs) {
            throw new AppException(
                "Student resit not found.",
                404,
                "Resit Not Found",
                "The requested resit could not be found or does not belong to the current school branch.",
                null
            );
        }

        return array_merge($this->describeResit($resit), [
            'payments' => $resit->studentResitTransactions
                ->sortByDesc('created_at')
                ->values()
                ->map(fn ($payment) => [
                    'id' => $payment->id,
                    'transaction_id' => $payment->transaction_id,
                    'amount' => (float) $payment->amount,
                    'payment_method' => $payment->payment_method,
                    'paid_at' => $payment->created_at,
                ]),
            'marks' => $resit->resitMark
                ->sortByDesc('created_at')
                ->values()
                ->map(fn ($mark) => [
                    'id' => $mark->id,
                    'score' => (float) $mark->score,
                    'grade' => $mark->grade?->grade?->letter_grade,
                    'grade_status' => $mark->grade?->grade_status,
                    'marked_at' => $mark->created_at,
                ]),
        ]);
    }

    /**
     * One resit in full: course, exam, semester, level, fee and payments, and
     * the resit result once marked. `amount` repeats `resit_fee` for clients
     * of the older list shape.
     */
    private function describeResit(Studentresit $resit): array
    {
        $specialty = $resit->exam?->schoolYear?->specialty;
        $transactions = $resit->studentResitTransactions;
        $fee = (float) $resit->fee;
        $mark = $resit->resitMark->sortByDesc('created_at')->first();

        return [
            'id' => $resit->id,
            'student_name' => $resit->student?->name,
            'student_username' => $resit->student?->username,
            'course_title' => $resit->courses?->course_title,
            'course_code' => $resit->courses?->course_code,
            'course_credit' => $resit->courses ? (float) $resit->courses->credit : null,
            'exam_name' => $resit->exam?->examType?->exam_name,
            'semester' => $resit->exam?->examType?->semesters?->name,
            'semester_id' => $resit->exam?->examType?->semester_id,
            'academic_year' => $resit->exam?->schoolYear?->systemAcademicYear?->name,
            'specialty_name' => $specialty?->specialty_name,
            'level_name' => $specialty?->level?->name,
            'level_number' => $specialty?->level?->level,
            'resit_fee' => $fee,
            'amount' => $fee,
            // amount_paid and balance are for the attempt the student is on now
            // (a failed resit is paid again); total_paid is every payment.
            'amount_paid' => $resit->paidForCurrentAttempt(),
            'total_paid' => $resit->paidAmount(),
            'balance' => $resit->balance(),
            'is_paid_for_current_attempt' => $resit->isPaidForCurrentAttempt(),
            'payment_status' => $resit->payment_status,
            'transactions' => $transactions->count(),
            'last_paid_at' => $transactions->max('created_at'),
            'attempts' => (int) $resit->attempts,
            'is_carry_over' => (bool) $resit->iscarry_over,
            'resit_score' => $mark ? (float) $mark->score : null,
            'resit_grade' => $mark?->grade?->grade?->letter_grade,
            'resit_grade_status' => $mark?->grade?->grade_status,
            'created_at' => $resit->created_at,
            'updated_at' => $resit->updated_at,
        ];
    }

    /** The student's resits in this branch, with everything describeResit reads. */
    private function studentResits($currentSchool, string $studentId)
    {
        return Studentresit::where('school_branch_id', $currentSchool->id)
            ->where('student_id', $studentId)
            ->with(self::RESIT_RELATIONS)
            ->orderBy('created_at');
    }

    /** A student may only list their own resits. */
    private function authoriseStudent(?object $authUser, string $studentId): void
    {
        if ($authUser instanceof Student && $authUser->id !== $studentId) {
            throw new AppException(
                "Not Allowed",
                403,
                "Resits Not Available",
                "You can only view your own resits.",
                null
            );
        }
    }

    /** Resits grouped by the semester of the exam they come from, in semester order. */
    private function groupBySemester($resits, string $suffix): array
    {
        return $resits
            ->groupBy(fn ($resit) => $resit->exam?->examType?->semester_id ?? 'unknown-semester')
            ->sortBy(fn ($group) => $group->first()->exam?->examType?->semesters?->count ?? PHP_INT_MAX)
            ->map(fn ($group, $semesterId) => [
                'type' => ($group->first()->exam?->examType?->semesters?->name ?? 'Unknown Semester') . ' ' . $suffix,
                'typeId' => (string) $semesterId,
                'resits' => $group->map(fn ($resit) => $this->describeResit($resit))->values()->all(),
            ])
            ->values()
            ->all();
    }

    public function getMyResits($currentSchool, $studentId)
    {
        $getResitData = Studentresit::where('school_branch_id', $currentSchool->id)
            ->where("student_id", $studentId)
            ->with(['courses', 'level', 'specialty', 'student', 'exam.examtype'])
            ->get();
        return $getResitData;
    }
    public function getResitEvaluationHelperData($currentSchool, $resitExamId, $candidateId)
    {
        try {
            $resitExam = ResitExam::find($resitExamId);
            if (!$resitExam) {
                throw new AppException(
                    "Resit Exam ID '{$resitExamId}' not found.",
                    404,
                    "Exam Not Found 🔎",
                    "The specified resit exam record could not be found.",
                    null
                );
            }

            $resitCandidate = ResitCandidates::with('student')->find($candidateId);
            if (!$resitCandidate) {
                throw new AppException(
                    "Resit Candidate ID '{$candidateId}' not found.",
                    404,
                    "Candidate Not Found 👤",
                    "The specified resit candidate record could not be found.",
                    null
                );
            }

            $resitCoursesIds = Resitexamtimetable::where("school_branch_id", $currentSchool->id)
                ->where("resit_exam_id", $resitExamId)
                ->pluck('course_id');

            if ($resitCoursesIds->isEmpty()) {
                throw new AppException(
                    "The resit exam timetable has not been created.",
                    404,
                    "Timetable Missing 📅",
                    "The resit exam schedule is empty. Please create the resit timetable first.",
                    null
                );
            }

            if (is_null($resitExam->grades_category_id)) {
                throw new AppException(
                    "The grading scale category has not been linked to this resit exam.",
                    400,
                    "Grading Scale Category Missing 🏷️",
                    "Please add the grading scale category ID to the resit exam configuration.",
                    null
                );
            }

            $studentResits = Studentresit::where("school_branch_id", $currentSchool->id)
                ->whereIn("course_id", $resitCoursesIds)
                ->where("student_id", $resitCandidate->student_id)
                ->with(['courses', 'level', 'specialty', 'student'])
                ->get();

            if ($studentResits->isEmpty()) {
                throw new AppException(
                    "No eligible resit records found for student ID '{$resitCandidate->student_id}' in the current exam scope.",
                    404,
                    "Student Resits Missing 📄",
                    "The student has no courses eligible for resit evaluation within the scope of this exam.",
                    null
                );
            }

            $examGrading = Grades::where("school_branch_id", $currentSchool->id)
                ->where("grades_category_id", $resitExam->grades_category_id)
                ->with('lettergrade')
                ->get();

            if ($examGrading->isEmpty()) {
                throw new AppException(
                    "The grade scale has not been configured.",
                    404,
                    "Grading Configuration Missing ⚙️",
                    "The grading scale associated with the exam category is empty. Please configure the grade scale.",
                    null
                );
            }

            return [
                'course_data' => $studentResits->pluck('courses')->unique('id')->values(),
                'student_data' => $resitCandidate->student,
                'exam_grading' => $examGrading
            ];
        } catch (AppException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new AppException(
                "An unexpected system error occurred while fetching resit evaluation data. Error: " . $e->getMessage(),
                500,
                "Data Fetching Failed 🛑",
                "An unknown system error prevented the retrieval of the resit evaluation data. Please contact support.",
                null
            );
        }
    }
    public function getResitScoresByCandidate($currentSchool, $candidateId)
    {
        try {
            $resitCandidate = ResitCandidates::with('student')->find($candidateId);
            $resitExam = ResitExam::find($resitCandidate->resit_exam_id);

            $examGrading = Grades::where("school_branch_id", $currentSchool->id)
                ->where("grades_category_id", $resitExam->grades_category_id)
                ->with('lettergrade')
                ->get();

            $courses = ResitMarks::where("school_branch_id", $currentSchool->id)
                ->where("resit_exam_id", $resitExam->id)
                ->where("student_id", $resitCandidate->student_id)
                //   ->where("level_id", $resitCandidate->level_id)
                // ->where("specialty_id", $resitCandidate->specialty_id)
                ->with(['course'])
                ->get();

            return [
                'marks_data' => $courses,
                'student_data' => $resitCandidate->student,
                'exam_grading' => $examGrading,
            ];
        } catch (Exception $e) {
        }
    }
    public function bulkDeleteStudentResit($studentResitIds, $currentSchool, $authAdmin)
    {
        $result = [];
        try {
            DB::beginTransaction();
            foreach ($studentResitIds as $studentResitId) {
                $studentResit = Studentresit::where("school_branch_id", $currentSchool->id)->findOrFail($studentResitId['resit_id']);
                $studentResit->delete();
                $result[] = $studentResit;
            }
            DB::commit();
            return $result;
        } catch (Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }
    public function bulkUpdateStudentResit($updateStudentResitList, $currentSchool, $authAdmin)
    {
        $result = [];
        try {
            DB::beginTransaction();
            foreach ($updateStudentResitList as $updateStudentResit) {
                $studentResit = StudentResit::where("school_branch_id", $currentSchool->id)->findOrFail($updateStudentResit->id);
                if ($studentResit) {
                    $cleanedData = array_filter($updateStudentResit, function ($value) {
                        return $value !== null && $value !== '';
                    });

                    if (!empty($cleanedData)) {
                        $studentResit->update($cleanedData);
                    }
                }
                $result[] = [
                    $studentResit
                ];
            }
            DB::commit();
            return $result;
        } catch (Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }
    public function getAllEligableStudents($currentSchool, $resitExamId)
    {
        $timetableEntries = Resitexamtimetable::where("school_branch_id", $currentSchool->id)
            ->where("resit_exam_id", $resitExamId)
            ->pluck('course_id')
            ->toArray();

        if (empty($timetableEntries)) {
            return [];
        }

        $studentResits = Studentresit::where("school_branch_id", $currentSchool->id)
            ->whereIn("course_id", $timetableEntries)
            ->with(['student', 'course'])
            ->get();

        $result = $studentResits->unique('student_id')->values()->all();

        return $result;
    }
    public function getEligableResitExamByStudent($currentSchool, $studentId)
    {
        $eligibleResitExams = collect();

        $studentResits = Studentresit::where("school_branch_id", $currentSchool->id)
            ->where("student_id", $studentId)
            ->pluck('course_id')
            ->toArray();

        if (empty($studentResits)) {
            return $eligibleResitExams;
        }

        $resitTimetableEntries = Resitexamtimetable::where("school_branch_id", $currentSchool->id)
            ->whereIn("course_id", $studentResits)
            ->with(['resitExam' => function ($query) {
                $query->whereIn("status", ["active", "pending"]);
            }])
            ->get();

        foreach ($resitTimetableEntries as $timetableEntry) {
            if ($timetableEntry->resitExam) {
                $eligibleResitExams->push($timetableEntry->resitExam);
            }
        }

        return $eligibleResitExams->unique('id')->values();
    }
    /**
     * All of a student's resits: carry-overs first (type "Carry Over"), then
     * one group per semester (type "<semester> Resit"). Each resit is
     * described in full, as getStudentResitDetails does.
     */
    public function getResitStudentId($currentSchool, $studentId, ?object $authUser = null)
    {
        $this->authoriseStudent($authUser, $studentId);
        $resits = $this->studentResits($currentSchool, $studentId)->get();

        $carryOvers = $resits->filter(fn ($resit) => (bool) $resit->iscarry_over);
        $groups = [];
        if ($carryOvers->isNotEmpty()) {
            $groups[] = [
                'type' => 'Carry Over',
                'typeId' => 'carry-over',
                'resits' => $carryOvers->map(fn ($resit) => $this->describeResit($resit))->values()->all(),
            ];
        }

        return [
            ...$groups,
            ...$this->groupBySemester($resits->reject(fn ($resit) => (bool) $resit->iscarry_over), 'Resit'),
        ];
    }

    /** A student's resits from one semester's exams, as one group (or [] when there are none). */
    public function getResitStudentIdSemesterId($currentSchool, $studentId, $semesterId, ?object $authUser = null)
    {
        $this->authoriseStudent($authUser, $studentId);
        $resits = $this->studentResits($currentSchool, $studentId)
            ->whereHas('exam.examType', fn ($query) => $query->where('semester_id', $semesterId))
            ->get();

        return $this->groupBySemester($resits, 'Resit')[0] ?? [];
    }

    /** A student's carry-overs, grouped by semester (type "<semester> Carry Over"). */
    public function getResitStudentIdCarryOver($currentSchool, $studentId, ?object $authUser = null)
    {
        $this->authoriseStudent($authUser, $studentId);
        $resits = $this->studentResits($currentSchool, $studentId)->where('iscarry_over', true)->get();

        return $this->groupBySemester($resits, 'Carry Over');
    }
}
