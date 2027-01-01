<?php

namespace App\Services\Student;

use App\Exceptions\AppException;
use App\Http\Resources\Student\StudentEnrollmentResource;
use App\Models\AcademicYear\SchoolAcademicYear;
use App\Models\AdditionalFees;
use App\Models\RegistrationFee;
use App\Models\SchoolBranchSetting;
use App\Models\Schoolbranches;
use App\Models\SettingDefination;
use App\Models\Specialty;
use App\Models\Student;
use App\Models\Student\StudentEnrollment;
use App\Models\Student\StudentTransferRequest;
use App\Models\Studentbatch;
use App\Models\Studentresit;
use App\Models\StudentResults;
use App\Models\TuitionFees;
use App\Notifications\AdminActivity\AdminActivity;
use App\Constant\Authorization\Permissions\Student\StudentPermissions;
use App\Services\Notification\AdminActivityNotifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Transfer requests between branches, of one school or of two.
 *
 * The student's branch asks (create), the receiving branch decides: it sees
 * everything about the student while the request is pending (dossier), then
 * approves it by placing the student in one of its specialties, academic
 * years and batches (which performs the transfer) or rejects it with a
 * reason. The asking branch can cancel a pending request. A student has at
 * most one pending request.
 */
class StudentTransferRequestService
{
    /** transfer.block_when_tuition_owed: see SettingDefinationSeeder::studentTransferSetting(). */
    public const BLOCK_WHEN_OWED = 'transfer.block_when_tuition_owed';

    public function __construct(private StudentEnrollmentService $enrollments) {}

    /**
     * Branches a student of $currentSchool can be transferred to: every other
     * branch, searched by branch or school name. Only what identifies the
     * branch is shown.
     */
    public function destinations(object $currentSchool, ?string $search): Collection
    {
        $search = trim((string) $search);

        return Schoolbranches::query()
            ->where('school_branches.id', '!=', $currentSchool->id)
            ->join('schools', 'schools.id', '=', 'school_branches.school_id')
            ->when($search !== '', fn(Builder $query) => $query->where(fn(Builder $query) => $query
                ->where('school_branches.name', 'like', "%{$search}%")
                ->orWhere('school_branches.abbreviation', 'like', "%{$search}%")
                ->orWhere('schools.name', 'like', "%{$search}%")))
            ->orderByRaw('case when school_branches.school_id = ? then 0 else 1 end', [$currentSchool->school_id])
            ->orderBy('schools.name')
            ->orderBy('school_branches.name')
            ->limit(25)
            ->get(['school_branches.id', 'school_branches.name', 'school_branches.abbreviation', 'school_branches.city', 'school_branches.school_id', 'schools.name as school_name'])
            ->map(fn($branch) => [
                'id' => $branch->id,
                'name' => $branch->name,
                'abbreviation' => $branch->abbreviation,
                'city' => $branch->city,
                'school_name' => $branch->school_name,
                'same_school' => $branch->school_id === $currentSchool->school_id,
            ]);
    }

    /**
     * What the asking branch needs before sending a request for the student:
     * whether they are already in a pending request, and whether unpaid
     * tuition blocks a transfer to another school.
     */
    public function eligibility(object $currentSchool, string $studentId): array
    {
        $student = $this->studentOf($currentSchool, $studentId);
        $owed = $this->tuitionOwed($student->id, $currentSchool->id);

        return [
            'student' => $this->studentSummary($student->load(['specialty.level', 'currentAvatar'])),
            'pending_request_id' => StudentTransferRequest::where('pending_student_id', $student->id)->value('id'),
            'tuition_owed' => $owed,
            'blocks_other_schools' => $owed > 0 && $this->blocksWhenOwed($currentSchool->id),
        ];
    }

    public function create(object $currentSchool, ?object $admin, array $data): StudentTransferRequest
    {
        $student = $this->studentOf($currentSchool, $data['student_id']);
        $to = Schoolbranches::with('school')->find($data['to_school_branch_id']);
        if (!$to) {
            throw $this->refusal('School Branch Not Found', 'Choose the school branch the student is transferring to.', 404);
        }
        if ($to->id === $currentSchool->id) {
            throw $this->refusal('Same Branch', 'The student is already enrolled in this branch. Choose another branch.');
        }
        if ($to->school_id !== $currentSchool->school_id && $this->blocksWhenOwed($currentSchool->id)) {
            $owed = $this->tuitionOwed($student->id, $currentSchool->id);
            if ($owed > 0) {
                throw $this->refusal(
                    'Tuition Fees Owed',
                    'This student still owes ' . number_format($owed, 0, '.', ',') . ' in tuition fees here. Record the payment before requesting a transfer to another school, or turn off Block Transfers to Other Schools While Tuition Is Owed in the settings.',
                    409
                );
            }
        }

        try {
            $request = DB::transaction(fn() => StudentTransferRequest::create([
                'student_id' => $student->id,
                'from_enrollment_id' => $student->currentEnrollment->id,
                'from_school_branch_id' => $currentSchool->id,
                'to_school_branch_id' => $to->id,
                'status' => StudentTransferRequest::PENDING,
                'reason' => $this->note($data['reason'] ?? null),
                'requested_by' => $admin?->id,
            ]));
        } catch (UniqueConstraintViolationException) {
            throw $this->refusal('Transfer Already Requested', 'This student already has a pending transfer request. Cancel it before requesting another one.', 409);
        }

        $from = Schoolbranches::with('school')->find($currentSchool->id);
        AdminActivityNotifier::notify($this->activity('requested', $request, $student, $from, $to), $to, $admin);

        return $this->find($request->id);
    }

    /**
     * The branch's requests: those it received (incoming) or sent (outgoing),
     * newest first, optionally of one status.
     */
    public function list(object $currentSchool, string $direction, ?string $status): Collection
    {
        $column = $direction === 'incoming' ? 'to_school_branch_id' : 'from_school_branch_id';

        return $this->query()
            ->where($column, $currentSchool->id)
            ->when($status && in_array($status, StudentTransferRequest::STATUSES, true), fn($query) => $query->where('status', $status))
            ->latest()
            ->get();
    }

    /**
     * One request of the branch, sent or received. While it is pending, and
     * for the receiving branch once approved, it carries the student's full
     * record; the receiving branch also gets its placement options.
     */
    public function show(object $currentSchool, string $requestId): array
    {
        $request = $this->involving($currentSchool, $requestId);
        $incoming = $request->to_school_branch_id === $currentSchool->id;

        return [
            'request' => $request,
            'direction' => $incoming ? 'incoming' : 'outgoing',
            'dossier' => $request->isPending() || ($incoming && $request->status === StudentTransferRequest::APPROVED)
                ? $this->dossier(Student::findOrFail($request->student_id))
                : null,
            'placement_options' => $incoming && $request->isPending() ? $this->placementOptions($currentSchool->id) : null,
        ];
    }

    /**
     * The receiving branch takes the student in: the transfer is made with
     * the placement it chose, and the request records the new enrolment.
     */
    public function approve(object $currentSchool, ?object $admin, string $requestId, array $placement): StudentTransferRequest
    {
        $request = $this->involving($currentSchool, $requestId);
        $this->assertDecidable($request, $currentSchool, 'approve');

        $this->enrollments->transfer(
            // The full student (the listing loads only a few columns).
            Student::findOrFail($request->student_id),
            $request->from_school_branch_id,
            ['school_branch_id' => $currentSchool->id] + $placement,
            function (array $result) use ($request, $admin) {
                // Inside the transfer's transaction: the request and the transfer succeed or fail together.
                $locked = StudentTransferRequest::whereKey($request->id)->lockForUpdate()->first();
                if (!$locked?->isPending()) {
                    throw $this->refusal('Request Already Decided', 'This transfer request was already approved, rejected or cancelled.', 409);
                }
                $locked->update([
                    'status' => StudentTransferRequest::APPROVED,
                    'decided_by' => $admin?->id,
                    'decided_at' => now(),
                    'to_enrollment_id' => $result['to']->id,
                ]);
            },
        );

        $request = $this->find($request->id);
        AdminActivityNotifier::notify($this->activity('approved', $request, $request->student, $request->toSchoolBranch, $request->fromSchoolBranch), $request->fromSchoolBranch, $admin);

        return $request;
    }

    public function reject(object $currentSchool, ?object $admin, string $requestId, ?string $note): StudentTransferRequest
    {
        $request = $this->involving($currentSchool, $requestId);
        $this->assertDecidable($request, $currentSchool, 'reject');

        $this->decide($request, StudentTransferRequest::REJECTED, $admin, $note);
        $request = $this->find($request->id);
        AdminActivityNotifier::notify($this->activity('rejected', $request, $request->student, $request->toSchoolBranch, $request->fromSchoolBranch), $request->fromSchoolBranch, $admin);

        return $request;
    }

    public function cancel(object $currentSchool, ?object $admin, string $requestId, ?string $note): StudentTransferRequest
    {
        $request = $this->involving($currentSchool, $requestId);
        if ($request->from_school_branch_id !== $currentSchool->id) {
            throw $this->refusal('Not Your Request', 'Only the school branch that sent this request can cancel it.', 403);
        }
        if (!$request->isPending()) {
            throw $this->refusal('Request Already Decided', 'Only a pending transfer request can be cancelled.', 409);
        }

        $this->decide($request, StudentTransferRequest::CANCELLED, $admin, $note);
        $request = $this->find($request->id);
        AdminActivityNotifier::notify($this->activity('cancelled', $request, $request->student, $request->fromSchoolBranch, $request->toSchoolBranch), $request->toSchoolBranch, $admin);

        return $request;
    }

    /**
     * Everything about the student, in every branch they studied in: the
     * receiving school decides on it.
     */
    public function dossier(Student $student): array
    {
        $student->loadMissing([
            'gender', 'relationship', 'guardian', 'studentBatch', 'currentAvatar', 'studentSource',
            'specialty.level', 'specialty.department',
            'currentEnrollment.schoolBranch.school', 'currentEnrollment.schoolAcademicYear.systemAcademicYear',
        ]);
        $branchNames = fn(Collection $rows) => Schoolbranches::whereIn('id', $rows->pluck('school_branch_id')->unique())->pluck('name', 'id');

        $results = StudentResults::where('student_id', $student->id)
            ->with(['exam.examtype.semesters', 'specialty:id,specialty_name', 'level:id,name'])
            ->get();
        $resultBranches = $branchNames($results);

        $resits = Studentresit::where('student_id', $student->id)
            ->with(['courses:id,course_code,course_title', 'exam.examType'])
            ->withCount('resitMark')
            ->get();
        $resitBranches = $branchNames($resits);

        $tuition = TuitionFees::where('student_id', $student->id)->withAmountPaid()
            ->with(['specialty:id,specialty_name', 'schoolAcademicYear.systemAcademicYear'])
            ->get();
        $registration = RegistrationFee::where('student_id', $student->id)->withSum('registrationFeeTransactions as amount_paid_sum', 'amount')->get();
        $additional = AdditionalFees::where('student_id', $student->id)->withSum('additionalFeeTranctions as amount_paid_sum', 'amount')->get();
        $feeBranches = $branchNames($tuition->concat($registration)->concat($additional));

        $enrollment = $student->currentEnrollment;

        return [
            'profile' => [
                'id' => $student->id,
                'name' => $student->name,
                'first_name' => $student->first_name,
                'last_name' => $student->last_name,
                'matricule' => $student->matricule,
                'email' => $student->email,
                'phone' => $student->phone,
                'date_of_birth' => $student->DOB ? substr((string) $student->DOB, 0, 10) : null,
                'gender' => $student->gender?->name,
                'source' => $student->studentSource?->name,
                'account_status' => $student->status,
                'profile_picture_url' => $student->currentAvatar?->url,
                'registered_at' => $student->created_at?->toDateString(),
            ],
            'current' => $enrollment ? [
                'school_name' => $enrollment->schoolBranch?->school?->name,
                'school_branch' => $enrollment->schoolBranch?->name,
                'specialty' => $student->specialty?->specialty_name,
                'level' => $student->specialty?->level?->name,
                'department' => $student->specialty?->department?->department_name,
                'batch' => $student->studentBatch?->name,
                'academic_year' => $enrollment->schoolAcademicYear?->systemAcademicYear?->name,
                'status' => $enrollment->enrollment_status,
                'enrolled_at' => $enrollment->enrolled_at?->toDateString(),
            ] : null,
            'guardian' => $student->guardian ? [
                'name' => $student->guardian->name,
                'relationship' => $student->relationship?->name,
                'phone' => $student->guardian->phone,
                'address' => $student->guardian->address,
            ] : null,
            'enrollments' => StudentEnrollmentResource::collection($this->enrollments->history($student))->resolve(),
            'results' => $results
                ->sortByDesc(fn($result) => (string) $result->exam?->start_date)
                ->map(fn($result) => [
                    'id' => $result->id,
                    'exam' => $result->exam?->examtype?->exam_name,
                    'semester' => $result->exam?->examtype?->semesterLabel(),
                    'exam_date' => $result->exam?->start_date ? substr((string) $result->exam->start_date, 0, 10) : null,
                    'school_branch' => $resultBranches[$result->school_branch_id] ?? null,
                    'specialty' => $result->specialty?->specialty_name,
                    'level' => $result->level?->name,
                    'gpa' => $result->gpa !== null ? (float) $result->gpa : null,
                    'total_score' => $result->total_score !== null ? (float) $result->total_score : null,
                    'status' => $result->exam_status,
                ])->values(),
            'resits' => $resits->map(fn($resit) => [
                'id' => $resit->id,
                'course_code' => $resit->courses?->course_code,
                'course_title' => $resit->courses?->course_title,
                'exam' => $resit->exam?->examType?->exam_name,
                'school_branch' => $resitBranches[$resit->school_branch_id] ?? null,
                'attempts' => $resit->attempts,
                'payment_status' => $resit->payment_status,
                'carry_over' => (bool) $resit->iscarry_over,
            ])->values(),
            'fees' => [
                'tuition' => $tuition->map(fn($fee) => [
                    'id' => $fee->id,
                    'school_branch' => $feeBranches[$fee->school_branch_id] ?? null,
                    'specialty' => $fee->specialty?->specialty_name,
                    'academic_year' => $fee->schoolAcademicYear?->systemAcademicYear?->name,
                    'total' => round((float) $fee->tution_fee_total, 2),
                    'paid' => round((float) $fee->amount_paid, 2),
                    'owed' => $fee->amount_left,
                ])->values(),
                'registration' => $registration->map(fn($fee) => [
                    'id' => $fee->id,
                    'school_branch' => $feeBranches[$fee->school_branch_id] ?? null,
                    'total' => round((float) $fee->amount, 2),
                    'paid' => $fee->paidAmount(),
                    'owed' => $fee->balance(),
                ])->values(),
                'additional' => $additional->map(fn($fee) => [
                    'id' => $fee->id,
                    'reason' => $fee->reason,
                    'school_branch' => $feeBranches[$fee->school_branch_id] ?? null,
                    'total' => round((float) $fee->amount, 2),
                    'paid' => $fee->paidAmount(),
                    'owed' => $fee->balance(),
                ])->values(),
                'owed' => round($tuition->sum('amount_left') + $registration->sum(fn($fee) => $fee->balance()) + $additional->sum(fn($fee) => $fee->balance()), 2),
            ],
        ];
    }

    /** Where the receiving branch can place the student: its specialties (with open academic years) and batches. */
    public function placementOptions(string $branchId): array
    {
        $specialties = Specialty::where('school_branch_id', $branchId)
            ->with('level:id,name,level')
            ->orderBy('specialty_name')
            ->get(['id', 'specialty_name', 'level_id', 'status']);
        $years = SchoolAcademicYear::whereIn('specialty_id', $specialties->pluck('id'))
            ->whereDate('end_date', '>=', now()->toDateString())
            ->with('systemAcademicYear:id,name')
            ->orderByDesc('start_date')
            ->get(['id', 'specialty_id', 'start_date', 'end_date', 'system_academic_year_id'])
            ->groupBy('specialty_id');

        return [
            'specialties' => $specialties->map(fn($specialty) => [
                'id' => $specialty->id,
                'name' => $specialty->specialty_name,
                'level_id' => $specialty->level_id,
                'level_name' => $specialty->level?->name,
                'academic_years' => $years->get($specialty->id, collect())->map(fn($year) => [
                    'id' => $year->id,
                    'name' => $year->systemAcademicYear?->name,
                    'start_date' => substr((string) $year->start_date, 0, 10),
                    'end_date' => substr((string) $year->end_date, 0, 10),
                ])->values(),
            ])->values(),
            'batches' => Studentbatch::where('school_branch_id', $branchId)->orderBy('name')->get(['id', 'name'])
                ->map(fn($batch) => ['id' => $batch->id, 'name' => $batch->name])->values(),
        ];
    }

    public function blocksWhenOwed(string $branchId): bool
    {
        $setting = SchoolBranchSetting::where('school_branch_id', $branchId)
            ->whereHas('settingDefination', fn($query) => $query->where('key', self::BLOCK_WHEN_OWED))
            ->first();
        // On unless the branch turned it off, including before the setting is seeded.
        $value = $setting?->value ?? SettingDefination::where('key', self::BLOCK_WHEN_OWED)->first()?->default_value ?? true;

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /** Tuition the student still owes in the branch. */
    public function tuitionOwed(string $studentId, string $branchId): float
    {
        return round((float) TuitionFees::where('student_id', $studentId)
            ->where('school_branch_id', $branchId)
            ->withAmountPaid()
            ->get()
            ->sum('amount_left'), 2);
    }

    private function decide(StudentTransferRequest $request, string $status, ?object $admin, ?string $note): void
    {
        DB::transaction(function () use ($request, $status, $admin, $note) {
            $locked = StudentTransferRequest::whereKey($request->id)->lockForUpdate()->first();
            if (!$locked?->isPending()) {
                throw $this->refusal('Request Already Decided', 'This transfer request was already approved, rejected or cancelled.', 409);
            }
            $locked->update([
                'status' => $status,
                'decision_note' => $this->note($note),
                'decided_by' => $admin?->id,
                'decided_at' => now(),
            ]);
        });
    }

    private function assertDecidable(StudentTransferRequest $request, object $currentSchool, string $action): void
    {
        if ($request->to_school_branch_id !== $currentSchool->id) {
            throw $this->refusal('Not Your Request', "Only the school branch the student is transferring to can {$action} this request.", 403);
        }
        if (!$request->isPending()) {
            throw $this->refusal('Request Already Decided', 'This transfer request was already approved, rejected or cancelled.', 409);
        }
    }

    /** A request the branch sent or received; any other reads as not found. */
    private function involving(object $currentSchool, string $requestId): StudentTransferRequest
    {
        $request = $this->query()
            ->where(fn($query) => $query->where('from_school_branch_id', $currentSchool->id)->orWhere('to_school_branch_id', $currentSchool->id))
            ->find($requestId);
        if (!$request) {
            throw $this->refusal('Transfer Request Not Found', 'This transfer request does not exist or does not concern your school branch.', 404);
        }

        return $request;
    }

    private function find(string $requestId): StudentTransferRequest
    {
        return $this->query()->findOrFail($requestId);
    }

    private function query(): Builder
    {
        return StudentTransferRequest::with([
            'student:id,name,first_name,last_name,matricule,specialty_id',
            'student.currentAvatar',
            'fromEnrollment.specialty:id,specialty_name,level_id',
            'fromEnrollment.specialty.level:id,name',
            'fromEnrollment.schoolAcademicYear.systemAcademicYear',
            'toEnrollment.specialty:id,specialty_name,level_id',
            'toEnrollment.specialty.level:id,name',
            'toEnrollment.schoolAcademicYear.systemAcademicYear',
            'fromSchoolBranch:id,name,abbreviation,city,school_id',
            'fromSchoolBranch.school:id,name',
            'toSchoolBranch:id,name,abbreviation,city,school_id',
            'toSchoolBranch.school:id,name',
            'requester:id,name,first_name,last_name',
            'decider:id,name,first_name,last_name',
        ]);
    }

    /** A student currently enrolled (active) in the branch. */
    private function studentOf(object $currentSchool, string $studentId): Student
    {
        $student = Student::inBranch($currentSchool->id, [StudentEnrollment::ACTIVE])->with('currentEnrollment')->find($studentId);
        if (!$student) {
            throw $this->refusal('Student Not Found', 'This student is not actively enrolled in your school branch.', 404);
        }

        return $student;
    }

    private function studentSummary(Student $student): array
    {
        return [
            'id' => $student->id,
            'name' => $student->name,
            'matricule' => $student->matricule,
            'specialty' => $student->specialty?->specialty_name,
            'level_name' => $student->specialty?->level?->name,
            'profile_picture_url' => $student->currentAvatar?->url,
        ];
    }

    private function activity(string $event, StudentTransferRequest $request, Student $student, ?Schoolbranches $by, ?Schoolbranches $other): AdminActivity
    {
        $name = AdminActivity::name($student->name);
        $byName = $this->branchLabel($by);
        $otherName = $this->branchLabel($other);
        [$title, $message] = match ($event) {
            'requested' => ['Transfer request received', ":actor of {$byName} asked to transfer the student {$name} to your school branch. Review their record and approve or reject the request."],
            'approved' => ['Transfer request approved', ":actor of {$byName} approved the transfer of {$name}. The student is now enrolled there; their records here stay with your branch."],
            'rejected' => ['Transfer request rejected', ":actor of {$byName} rejected the transfer of {$name}." . ($request->decision_note ? ' Reason: ' . rtrim($request->decision_note, '.') . '.' : '')],
            'cancelled' => ['Transfer request cancelled', ":actor of {$byName} cancelled their request to transfer {$name} to your school branch."],
        };

        return new AdminActivity(
            type: "student_transfer_{$event}",
            title: $title,
            message: $message,
            permission: StudentPermissions::VIEW,
            subject: ['type' => 'student_transfer_request', 'id' => $request->id, 'name' => $student->name, 'branch' => $otherName],
        );
    }

    private function branchLabel(?Schoolbranches $branch): string
    {
        if (!$branch) {
            return 'another school';
        }
        $school = $branch->relationLoaded('school') ? $branch->school : $branch->school()->first();
        $label = $school && $school->name !== $branch->name ? "{$school->name} ({$branch->name})" : ($school->name ?? $branch->name);

        return AdminActivity::name($label);
    }

    private function note(?string $note): ?string
    {
        $note = trim((string) $note);

        return $note === '' ? null : $note;
    }

    private function refusal(string $title, string $message, int $status = 422): AppException
    {
        return new AppException($message, $status, $title, $message);
    }
}
