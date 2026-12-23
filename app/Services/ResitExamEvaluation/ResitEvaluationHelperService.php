<?php

namespace App\Services\ResitExamEvaluation;

use App\Exceptions\AppException;
use App\Models\ResitCandidates;
use App\Models\Studentresit;
use App\Models\ResitExamRef;
use App\Services\Resit\ResitEvaluationPolicy;

class ResitEvaluationHelperService
{
    public function __construct(private ResitEvaluationPolicy $policy) {}

    public function getResitEvaluationHelper(string $candidateId, object $currentSchool)
    {
        $candidate = ResitCandidates::where("school_branch_id", $currentSchool->id)
            ->with([
                'resitExam.examGradeScale.schoolGradeScale.grade',
                'resitExam.examType',
                'resitExam.schoolYear.schoolSemester.semester',
                'resitExam.schoolYear.specialty',
                'student'
            ])
            ->find($candidateId);

        if (!$candidate) {
            throw new AppException(
                "The selected candidate could not be found.",
                404,
                "Candidate Not Found",
                "Please verify that the selected candidate exists or has not been removed.",
                "/candidates"
            );
        }

        $resitExam = $candidate->resitExam;

        if (!$resitExam) {
            throw new AppException(
                "The exam associated with this candidate could not be found.",
                404,
                "Exam Not Found",
                "Please verify that the candidate is assigned to a valid exam.",
                "/exams"
            );
        }

        if (!$resitExam->examGradeScale) {
            throw new AppException(
                'Exam Grade Scale Not Set',
                400,
                'Grade Scale Not Set',
                'The grade scale for this exam has not been set. Please set the grade scale in the exam settings to proceed.',
                "/exams/{$resitExam->id}/edit"
            );
        }

        if ($resitExam->examGradeScale->schoolGradeScale->isEmpty()) {
            throw new AppException(
                'Exam Grade Scale Not Configured',
                404,
                'Grade Scale Not Configured',
                'The grade scale has been set for this exam, but this grade scale has not been configured yet. Please ensure that grades have been set up for this scale.',
                "/grades-categories"
            );
        }


        $examIds = ResitExamRef::where(
            'resit_exam_id',
            $resitExam->id
        )
            ->pluck('exam_id');

        // An End of Year Resit references the exams of every semester, so
        // each course says which semester (and exam) it was failed in.
        $resitableCourses = Studentresit::with(['courses', 'exam.examType.semesters'])
            ->withSum('studentResitTransactions as amount_paid_sum', 'amount')
            ->withCount('resitMark')
            ->where('school_branch_id', $currentSchool->id)
            ->where('student_id', $candidate->student_id)
            ->whereIn('exam_id', $examIds)
            ->get();

        // With "Only Evaluate Paid Resits" on, unpaid resits are left out of
        // the courses to score and listed apart, so the dialog can say why.
        $requiresPayment = $this->policy->requiresPayment($currentSchool->id);
        $unpaid = $this->policy->unpaid($resitableCourses, $currentSchool->id);
        $evaluable = $resitableCourses->whereNotIn('id', $unpaid->pluck('id'));

        return [
            'grade_scale' => $resitExam->examGradeScale->schoolGradeScale,
            'requires_payment' => $requiresPayment,
            'unpaid_courses' => $unpaid->map(fn($c) => [
                "resit_id" => $c->id,
                "course_id" => $c->courses->id ?? null,
                "course_title" => $c->courses->course_title ?? null,
                "course_code" => $c->courses->course_code ?? null,
                "semester" => $c->exam?->examType?->semesters?->name,
                "resit_fee" => (float) $c->fee,
                "amount_paid" => $c->paidForCurrentAttempt(),
                "balance" => $c->balance(),
                "attempt" => $c->attempts + 1,
            ])->values(),
            'courses' => $evaluable->map(fn($c) => [
                "resit_id" => $c->id,
                "course_id" => $c->courses->id ?? null,
                "course_title" => $c->courses->course_title ?? null,
                "course_code" => $c->courses->course_code ?? null,
                "course_credit" => $c->courses->credit ?? null,
                "course_description" => $c->courses->description ?? null,
                "semester_id" => $c->exam?->examType?->semester_id,
                "semester" => $c->exam?->examType?->semesters?->name,
                "semester_count" => $c->exam?->examType?->semesters?->count,
                "exam_id" => $c->exam_id,
                "exam_name" => $c->exam?->examType?->exam_name,
            ])->sortBy(fn($course) => [(int) ($course['semester_count'] ?? PHP_INT_MAX), $course['course_code'] ?? ''])->values(),
            'is_end_of_year' => (bool) $resitExam->examType?->isEndOfYearResit(),
            'max_gpa' => 4.00,
            "resit_exam" => $candidate->resitExam->withoutRelations()
        ];
    }
    public function getResitUpdateEvaluationHelper(string $candidateId, object $currentSchool)
    {
        $candidate = ResitCandidates::where("school_branch_id", $currentSchool->id)
            ->with([
                'resitExam.examGradeScale.schoolGradeScale.grade',
                'resitExam.schoolYear.schoolSemester.semester',
                'resitScores.resit' => function ($query) {
                    $query->withTrashed();
                },
                'resitExam.schoolYear.specialty',
                'resitScores.resit.courses.types',
                'resitScores.resit.exam.examType.semesters',
                'resitExam.examType',
                'resitScores.grade.grade',
                'student'
            ])
            ->find($candidateId);

        if (!$candidate) {
            throw new AppException(
                "The selected candidate could not be found.",
                404,
                "Candidate Not Found",
                "Please verify that the selected candidate exists or has not been removed.",
                "/candidates"
            );
        }

        $resitExam = $candidate->resitExam;

        if (!$resitExam) {
            throw new AppException(
                "The exam associated with this candidate could not be found.",
                404,
                "Exam Not Found",
                "Please verify that the candidate is assigned to a valid exam.",
                "/exams"
            );
        }

        if (!$resitExam->examGradeScale) {
            throw new AppException(
                'Exam Grade Scale Not Set',
                400,
                'Grade Scale Not Set',
                'The grade scale for this exam has not been set. Please set the grade scale in the exam settings to proceed.',
                "/exams/{$resitExam->id}/edit"
            );
        }

        if ($resitExam->examGradeScale->schoolGradeScale->isEmpty()) {
            throw new AppException(
                'Exam Grade Scale Not Configured',
                404,
                'Grade Scale Not Configured',
                'The grade scale has been set for this exam, but this grade scale has not been configured yet. Please ensure that grades have been set up for this scale.',
                "/grades-categories"
            );
        }

        return [
            'grade_scale' => $resitExam->examGradeScale->schoolGradeScale,
            'courses' => $candidate->resitScores->map(fn($score) => [
                "id" => $score->id,
                "course_id" => $score->resit->courses->id ?? null,
                "course_title" => $score->resit->courses->course_title ?? null,
                "course_code" => $score->resit->courses->course_code ?? null,
                "course_credit" => $score->resit->courses->credit ?? null,
                "score" => (float) ($score->score ?? 0),
                "grade_points" => (float) ($score->grade?->grade_points ?? 0),
                "performance" => $score->grade?->performance,
                "result" => $score->grade?->result,
                "resit_result" => $score->grade?->resit_result,
                "grade" => $score->grade?->grade?->letter_grade,
                "semester_id" => $score->resit?->exam?->examType?->semester_id,
                "semester" => $score->resit?->exam?->examType?->semesters?->name,
                "semester_count" => $score->resit?->exam?->examType?->semesters?->count,
                "exam_name" => $score->resit?->exam?->examType?->exam_name,
            ])->sortBy(fn($course) => [(int) ($course['semester_count'] ?? PHP_INT_MAX), $course['course_code'] ?? ''])->values(),
            'is_end_of_year' => (bool) $resitExam->examType?->isEndOfYearResit(),
            'max_gpa' => 4.00,
            "resit_exam" => $candidate->resitExam->withoutRelations()
        ];
    }
}
