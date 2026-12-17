<?php

namespace App\Services\Student;

use App\Exceptions\AppException;
use App\Models\Student;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Deleting a student is only allowed while the student has no history worth
 * keeping: no fee payments, exam scores, resits, activation, promotion or
 * election records. A student with history is deactivated or marked as a
 * drop-out instead. Records created for a new student (unpaid fees, exam
 * registrations without scores, photos, sessions...) are removed with them.
 */
class StudentDeletionService
{
    /** What is removed together with a deletable student, for the confirmation. */
    public const REMOVED_WITH_STUDENT = [
        'Unpaid registration, tuition and additional fees',
        'Fee waivers',
        'Exam registrations without scores',
        'Profile photos, sign-in sessions and devices',
    ];

    /**
     * Each student's blockers.
     *
     * @return array{students: array, deletable_count: int, blocked_count: int, removes: array}
     */
    public function check(array $studentIds, object $currentSchool): array
    {
        $students = Student::where('school_branch_id', $currentSchool->id)
            ->whereIn('id', $studentIds)
            ->get(['id', 'name', 'first_name', 'last_name']);

        $rows = $students->map(function (Student $student) {
            $blockers = $this->blockers($student);
            return [
                'id' => $student->id,
                'name' => $student->name ?: trim("{$student->first_name} {$student->last_name}"),
                'deletable' => empty($blockers),
                'blockers' => $blockers,
            ];
        })->values();

        return [
            'students' => $rows->all(),
            'deletable_count' => $rows->where('deletable', true)->count(),
            'blocked_count' => $rows->where('deletable', false)->count(),
            'removes' => self::REMOVED_WITH_STUDENT,
        ];
    }

    /**
     * Records that keep the student from being deleted.
     *
     * @return array<int, array{key: string, label: string, count: int}>
     */
    public function blockers(Student $student): array
    {
        $id = $student->id;
        $tuitionIds = DB::table('tuition_fees')->where('student_id', $id)->pluck('id');
        $registrationIds = DB::table('registration_fees')->where('student_id', $id)->pluck('id');
        $additionalIds = DB::table('additional_fees')->where('student_id', $id)->pluck('id');
        $candidateIds = DB::table('exam_candidates')->where('student_id', $id)->pluck('id');

        $counts = [
            'payments' => [
                'fee payment',
                $this->countIn('tuition_fee_transactions', 'tuition_id', $tuitionIds)
                + $this->countIn('registration_fee_transactions', 'registrationfee_id', $registrationIds)
                + $this->countIn('additional_fee_transactions', 'fee_id', $additionalIds),
            ],
            'scores' => [
                'exam score',
                $this->countIn('exam_scores', 'candidate_id', $candidateIds)
                + DB::table('student_results')->where('student_id', $id)->count(),
            ],
            'resits' => [
                'resit record',
                DB::table('student_resits')->where('student_id', $id)->count()
                + DB::table('resit_candidates')->where('student_id', $id)->count(),
            ],
            'activation' => [
                'account activation',
                DB::table('activation_code_usages')->where('actorable_id', $id)->count(),
            ],
            'promotions' => [
                'promotion or graduation record',
                DB::table('student_promotion_records')->where('student_id', $id)->count()
                + DB::table('graduation_records')->where('student_id', $id)->count(),
            ],
            'elections' => [
                'election record',
                DB::table('election_applications')->where('applicantable_id', $id)->count()
                + DB::table('election_candidates')->where('candidateable_id', $id)->count()
                + DB::table('election_office_holders')->where('holderable_id', $id)->count()
                + DB::table('election_votes')->where('votable_id', $id)->count(),
            ],
        ];

        $blockers = [];
        foreach ($counts as $key => [$label, $count]) {
            if ($count > 0) {
                $blockers[] = ['key' => $key, 'label' => $label, 'count' => $count];
            }
        }
        return $blockers;
    }

    /** Throws when the students cannot all be deleted, naming who and why. */
    public function assertDeletable(Collection $students): void
    {
        $blocked = $students
            ->map(fn (Student $s) => ['student' => $s, 'blockers' => $this->blockers($s)])
            ->filter(fn ($row) => !empty($row['blockers']));

        if ($blocked->isEmpty()) {
            return;
        }

        $first = $blocked->first();
        $name = $first['student']->name ?: trim("{$first['student']->first_name} {$first['student']->last_name}");
        $reasons = collect($first['blockers'])->pluck('label')->map(fn ($l) => "{$l}s")->implode(', ');
        $others = $blocked->count() - 1;

        throw new AppException(
            "Student has records that must be kept",
            409,
            "Student Can't Be Deleted",
            "{$name} has {$reasons}" . ($others > 0 ? " (and {$others} more selected student" . ($others > 1 ? 's' : '') . " have history)" : '')
                . ". Deactivate the account or mark the student as a drop-out to keep these records.",
            null
        );
    }

    /** Removes the student's disposable records, then the student. Call inside a transaction. */
    public function purge(Student $student): void
    {
        $id = $student->id;
        foreach (['fee_waivers', 'registration_fees', 'tuition_fees', 'additional_fees', 'exam_candidates', 'student_avatars'] as $table) {
            DB::table($table)->where('student_id', $id)->delete();
        }
        $morphs = [
            'election_participants' => 'participantable_id',
            'personal_access_tokens' => 'tokenable_id',
            'user_devices' => 'devicesable_id',
            'notification_preferences' => 'notifiable_id',
            'notifications' => 'notifiable_id',
            'otp' => 'actorable_id',
            'password_reset_tokens' => 'actorable_id',
            'event_invitee' => 'actorable_id',
            'event_likes' => 'likeable_id',
            'user_badges' => 'actorable_id',
        ];
        foreach ($morphs as $table => $column) {
            DB::table($table)->where($column, $id)->delete();
        }
        $student->delete();
    }

    private function countIn(string $table, string $column, Collection $ids): int
    {
        return $ids->isEmpty() ? 0 : DB::table($table)->whereIn($column, $ids)->count();
    }
}
