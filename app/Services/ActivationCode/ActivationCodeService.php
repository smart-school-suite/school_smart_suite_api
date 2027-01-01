<?php

namespace App\Services\ActivationCode;

use App\Constant\Enums\SystemState;
use App\Exceptions\AppException;
use App\Models\AcademicYear\SchoolAcademicYear;
use App\Models\ActivationCode;
use App\Models\ActivationCodeType;
use App\Models\ActivationCodeUsage;
use App\Models\PaymentMethod;
use App\Models\SchoolTransaction;
use App\Models\Student;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Carbon\Carbon;
use App\Models\Teacher;
use App\Notifications\ActivationCode\Admin\AdminPurchaseSuccessfullNotification;
use App\Notifications\ActivationCode\Teacher\TeacherSubscribedNotification;
use App\Notifications\ActivationCode\Student\StudentSubscribedNotification;

class ActivationCodeService
{
    public function purchaseActivationCode(array $payload, object $currentSchool, object $authAdmin)
    {
        $paymentMethod = PaymentMethod::find($payload['payment_method_id']);
        if (!$paymentMethod) {
            throw new AppException(
                "Payment Method Not Found",
                404,
                "Invalid Payment Method",
                "The selected payment method was not found. Please choose a valid one."
            );
        }

        if ($paymentMethod->status === SystemState::INACTIVE->value) {
            throw new AppException(
                "Payment Method Unavailable",
                400,
                "Payment Method Unavailable",
                "The selected payment method ({$paymentMethod->name}) is currently unavailable. Please choose another."
            );
        }

        $teacherCount = (int) ($payload['teacher_code_count'] ?? 0);
        $studentCount = (int) ($payload['student_code_count'] ?? 0);

        if ($teacherCount <= 0 && $studentCount <= 0) {
            throw new AppException(
                "Invalid Quantity",
                400,
                "No Codes Requested",
                "You must request at least one teacher or student activation code."
            );
        }

        // One active code type (price) per country and type; each code is
        // linked to its type through activation_code_type_id.
        $types = ActivationCodeType::where('country_id', $currentSchool->school->country_id)
            ->whereIn('type', ['teacher', 'student'])
            ->where('status', SystemState::ACTIVE->value)
            ->get(['id', 'price', 'type'])
            ->keyBy('type');

        $teacherPrice = (float) ($types['teacher']->price ?? 0);
        $studentPrice = (float) ($types['student']->price ?? 0);

        if ($teacherCount > 0 && !$teacherPrice) {
            throw new AppException(
                "Pricing Missing",
                400,
                "Teacher Pricing Not Configured",
                "Teacher activation code pricing is not set for your country."
            );
        }

        if ($studentCount > 0 && !$studentPrice) {
            throw new AppException(
                "Pricing Missing",
                400,
                "Student Pricing Not Configured",
                "Student activation code pricing is not set for your country."
            );
        }

        $totalAmount = ($teacherCount * $teacherPrice) + ($studentCount * $studentPrice);

        if ($totalAmount <= 0) {
            throw new AppException(
                "Invalid Amount",
                400,
                "Zero Amount",
                "The total transaction amount cannot be zero."
            );
        }

        // The purchase and its codes are stored together: each code keeps
        // the transaction it was bought in.
        [$transaction, $codes] = DB::transaction(function () use ($currentSchool, $paymentMethod, $types, $teacherCount, $studentCount, $teacherPrice, $studentPrice, $totalAmount) {
            $transaction = SchoolTransaction::create([
                'type' => 'activation_code_purchase',
                'amount' => $totalAmount,
                'payment_ref' => 'PAY-' . strtoupper(Str::random(10)),
                'transaction_id' => 'TRX-' . strtoupper(Str::random(12)),
                'status' => 'completed',
                'payment_method_id' => $paymentMethod->id,
                'country_id' => $currentSchool->school->country_id,
                'school_branch_id' => $currentSchool->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $codes = [];
            $expiresAt = Carbon::now()->addYear();

            for ($i = 0; $i < $teacherCount; $i++) {
                $codes[] = [
                    'id' => (string) Str::uuid(),
                    'code' => 'TEA-' . strtoupper(Str::random(8)),
                    'activation_code_type_id' => $types['teacher']->id,
                    'school_transaction_id' => $transaction->id,
                    'price' => $teacherPrice,
                    'duration' => 365,
                    'expires_at' => $expiresAt,
                    'school_branch_id' => $currentSchool->id,
                    'country_id' => $currentSchool->school->country_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            for ($i = 0; $i < $studentCount; $i++) {
                $codes[] = [
                    'id' => (string) Str::uuid(),
                    'code' => 'STU-' . strtoupper(Str::random(8)),
                    'activation_code_type_id' => $types['student']->id,
                    'school_transaction_id' => $transaction->id,
                    'price' => $studentPrice,
                    'duration' => 365,
                    'expires_at' => $expiresAt,
                    'school_branch_id' => $currentSchool->id,
                    'country_id' => $currentSchool->school->country_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            ActivationCode::insert($codes);

            return [$transaction, $codes];
        });

        $authAdmin->notify(new AdminPurchaseSuccessfullNotification(
            [
                [
                    'type' => 'teacher',
                    'quantity' => $teacherCount,
                    'duration' => 365,
                ],
                [
                    'type' => 'student',
                    'quantity' => $studentCount,
                    'duration' => 365,
                ],
            ],
            $totalAmount
        ));
        return [
            'transaction' => $transaction,
            'codes_generated' => $codes,
            'total_amount' => $totalAmount,
            'teacher_codes' => $teacherCount,
            'student_codes' => $studentCount,
        ];
    }
    /**
     * Every code of the branch with what a details view needs: its price
     * and validity, the purchase it came from and, once used, who redeemed
     * it, when, until when and (students) for which school year.
     */
    public function getSchoolBranchActivationCodes(object $currentSchool)
    {
        $activationCodes = ActivationCode::where("school_branch_id", $currentSchool->id)
            ->with([
                'activationCodeType',
                'transaction.paymentMethod',
                'activationCodeUsage.actorable',
                'activationCodeUsage.schoolAcademicYear.systemAcademicYear',
            ])
            ->orderByDesc('created_at')
            ->get();
        $resolver = app(StudentActivationYear::class);

        return $activationCodes->map(function ($a) use ($resolver) {
            $now = now();
            $usage = $a->activationCodeUsage->first();
            $isUsed = $usage !== null;
            $isExpired = $a->expires_at && $now->greaterThan($a->expires_at);
            $actor = $usage?->actorable;

            return [
                "id" => $a->id,
                "created_at" => $a->created_at,
                "updated_at" => $a->updated_at,
                'code' => $a->code,
                'code_type' => $a->activationCodeType?->type,
                'status' => $isExpired ? 'expired' : 'active',
                'used_status' => $isUsed ? "used" : "unused",
                'price' => $a->price,
                'duration' => $a->duration,
                'expires_at' => $a->expires_at,
                'expires_in' => (!$isUsed && $a->expires_at) ? $now->diffForHumans($a->expires_at, [
                    'parts' => 2,
                    'short' => false,
                    'syntax' => \Carbon\CarbonInterface::DIFF_RELATIVE_TO_NOW,
                ]) : null,
                'transaction' => $a->transaction ? [
                    'id' => $a->transaction->id,
                    'transaction_id' => $a->transaction->transaction_id,
                    'payment_ref' => $a->transaction->payment_ref,
                    'payment_method' => $a->transaction->paymentMethod?->name,
                    'amount' => $a->transaction->amount,
                    'created_at' => $a->transaction->created_at,
                ] : null,
                'usage' => $usage ? [
                    'account_type' => str($usage->actorable_type)->afterLast('\\')->lower()->value(),
                    'account_id' => $usage->actorable_id,
                    'name' => $actor?->name,
                    'first_name' => $actor?->first_name,
                    'last_name' => $actor?->last_name,
                    'username' => $actor?->username,
                    'profile_picture' => $actor?->profile_picture,
                    'activated_at' => $usage->activated_at?->toDateTimeString(),
                    'expires_at' => $usage->expires_at?->toDateTimeString(),
                    'school_year' => $resolver->label($usage->schoolAcademicYear),
                    'status' => $usage->expires_at && $usage->expires_at->isFuture() ? 'active' : 'expired',
                ] : null,
            ];
        });
    }
    /**
     * Activates a student account for one school academic year with an
     * unused student code (see StudentActivationYear for which year and until
     * when). Runs in one transaction with the student and the code locked, so
     * two requests can never redeem the same code or activate the student
     * twice; unique indexes back this up in the database.
     */
    public function activateStudentAccount(array $payload, object $currentSchool)
    {
        $resolver = app(StudentActivationYear::class);

        try {
            $result = DB::transaction(function () use ($payload, $currentSchool, $resolver) {
                $student = Student::inBranch($currentSchool->id)
                    ->lockForUpdate()
                    ->find($payload['student_id']);

                if (!$student) {
                    throw new AppException(
                        "Student Not Found",
                        404,
                        "Student Not Found",
                        "The student account could not be found. Please ensure it has not been deleted."
                    );
                }

                $year = $resolver->forStudent($student);
                if (!$year) {
                    throw new AppException(
                        "No academic year to activate the student for",
                        422,
                        "No Academic Year",
                        "{$student->name}'s specialty has no academic year that is running or coming up. Create the specialty's school academic year first; the activation lasts until it ends."
                    );
                }
                // Locked so the year's dates can't be edited while it is being
                // used (the update policy then sees this activation).
                SchoolAcademicYear::lockForUpdate()->find($year->id);
                $yearLabel = $resolver->label($year);

                $sameYear = ActivationCodeUsage::where('actorable_type', Student::class)
                    ->where('actorable_id', $student->id)
                    ->where('school_academic_year_id', $year->id)
                    ->first();
                if ($sameYear) {
                    throw new AppException(
                        "Student already activated for {$yearLabel}",
                        409,
                        "Already Activated",
                        "{$student->name} was already activated for {$yearLabel} on {$sameYear->activated_at?->format('d M Y')}. An account is activated once per academic year."
                    );
                }

                $activeUsage = ActivationCodeUsage::where('actorable_id', $student->id)
                    ->where('actorable_type', Student::class)
                    ->where('expires_at', '>', now())
                    ->first();
                if ($activeUsage) {
                    throw new AppException(
                        "Active Subscription Exists",
                        409,
                        "Already Subscribed",
                        "{$student->name} already has an active subscription until {$activeUsage->expires_at?->format('d M Y')}. Only one active subscription is allowed per student."
                    );
                }

                $code = $this->findRedeemableCode($payload['activation_code'] ?? '', $currentSchool, 'student', lock: true);

                if ($code->expires_at <= now()) {
                    throw new AppException(
                        "Code Expired",
                        409,
                        "Code Expired",
                        "The activation code '{$payload['activation_code']}' has expired. Please use a valid, non-expired code."
                    );
                }

                $expiresAt = $resolver->expiresAt($year, $code);

                $codeUsage = ActivationCodeUsage::create([
                    'school_branch_id' => $currentSchool->id,
                    'activation_code_id' => $code->id,
                    'school_academic_year_id' => $year->id,
                    'country_id' => $currentSchool->school->country_id,
                    'activated_at' => now(),
                    'expires_at' => $expiresAt,
                    'actorable_id' => $student->id,
                    'actorable_type' => Student::class,
                ]);

                // The usage row is the subscription; sub_status is the only
                // subscription column students have.
                $student->update(['sub_status' => 'subscribed']);

                return [$student, $codeUsage, $year, $yearLabel, $expiresAt];
            });
        } catch (UniqueConstraintViolationException $e) {
            // Another request redeemed the code or activated the student a
            // moment earlier; the unique indexes refused the duplicate.
            throw new AppException(
                "Activation already recorded",
                409,
                "Already Activated",
                "This code or this student was just activated by another request. Refresh and check the student's status before trying again.",
                null,
                $e
            );
        }

        [$student, $codeUsage, $year, $yearLabel, $expiresAt] = $result;

        $student->notify(new StudentSubscribedNotification(
            $expiresAt->toDateString()
        ));

        return [
            'message' => "Student account activated for {$yearLabel}.",
            'activation' => $codeUsage,
            'student' => $student->fresh(),
            'school_academic_year' => [
                'id' => $year->id,
                'name' => $yearLabel,
                'start_date' => substr((string) $year->start_date, 0, 10),
                'end_date' => substr((string) $year->end_date, 0, 10),
            ],
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * What activating this student would do, for the activation drawer:
     * the academic year, when the subscription would end, and why it can't
     * be activated (if it can't).
     */
    public function previewStudentActivation(object $currentSchool, string $studentId): array
    {
        $student = Student::inBranch($currentSchool->id)
            ->with(['specialty.level', 'currentAvatar'])
            ->find($studentId);
        if (!$student) {
            throw new AppException(
                "Student Not Found",
                404,
                "Student Not Found",
                "The student account could not be found. Please ensure it has not been deleted."
            );
        }

        $resolver = app(StudentActivationYear::class);
        $year = $resolver->forStudent($student);
        $usages = ActivationCodeUsage::where('actorable_type', Student::class)
            ->where('actorable_id', $student->id)
            ->with(['activationCode:id,code', 'schoolAcademicYear.systemAcademicYear'])
            ->orderByDesc('activated_at')
            ->get();
        $active = $usages->first(fn ($usage) => $usage->expires_at && $usage->expires_at->isFuture());
        $sameYear = $year ? $usages->firstWhere('school_academic_year_id', $year->id) : null;

        $reason = match (true) {
            !$year => "The student's specialty has no academic year that is running or coming up. Create the specialty's school academic year first.",
            (bool) $sameYear => "Already activated for {$resolver->label($year)} on {$sameYear->activated_at?->format('d M Y')}.",
            (bool) $active => "Already subscribed until {$active->expires_at?->format('d M Y')}.",
            default => null,
        };

        return [
            'student' => [
                'id' => $student->id,
                'name' => $student->name,
                'first_name' => $student->first_name,
                'last_name' => $student->last_name,
                'username' => $student->username,
                'profile_picture' => $student->currentAvatar?->object_key ?? $student->profile_picture,
                'profile_picture_url' => $student->currentAvatar?->url,
                'specialty_name' => $student->specialty?->specialty_name,
                'level_name' => $student->specialty?->level?->name,
            ],
            'school_academic_year' => $year ? [
                'id' => $year->id,
                'name' => $resolver->label($year),
                'start_date' => substr((string) $year->start_date, 0, 10),
                'end_date' => substr((string) $year->end_date, 0, 10),
                'status' => $resolver->status($year),
            ] : null,
            'can_activate' => $reason === null,
            'reason' => $reason,
            'expires_at' => $year && $reason === null ? $resolver->expiresAt($year)->toDateTimeString() : null,
            'history' => $usages->map(fn ($usage) => [
                'code' => $usage->activationCode?->code,
                'school_year' => $resolver->label($usage->schoolAcademicYear),
                'activated_at' => $usage->activated_at?->toDateTimeString(),
                'expires_at' => $usage->expires_at?->toDateTimeString(),
                'status' => $usage->expires_at && $usage->expires_at->isFuture() ? 'active' : 'expired',
            ])->values(),
        ];
    }
    /**
     * Teacher activations are not tied to an academic year: whenever the
     * code is redeemed, access lasts this many days.
     */
    public const TEACHER_ACTIVATION_DAYS = 365;

    /**
     * Activates a teacher account for TEACHER_ACTIVATION_DAYS from now with
     * an unused teacher code. Runs in one transaction with the teacher and
     * the code locked, so two requests can never redeem the same code or
     * give the teacher two overlapping subscriptions. An activation counts in
     * the branch that paid for it: a teacher in two branches has one in each.
     */
    public function activateTeacherAccount(array $payload, object $currentSchool)
    {
        try {
            [$teacher, $codeUsage, $expiresAt] = DB::transaction(function () use ($payload, $currentSchool) {
                $teacher = Teacher::inBranch($currentSchool->id)
                    ->lockForUpdate()
                    ->find($payload['teacher_id']);

                if (!$teacher) {
                    throw new AppException(
                        "Teacher Not Found",
                        404,
                        "Teacher Not Found",
                        "The teacher account could not be found. Please ensure it has not been deleted."
                    );
                }

                $activeUsage = ActivationCodeUsage::where('actorable_id', $teacher->id)
                    ->where('actorable_type', Teacher::class)
                    ->where('school_branch_id', $currentSchool->id)
                    ->where('expires_at', '>', now())
                    ->first();

                if ($activeUsage) {
                    throw new AppException(
                        "Active Subscription Exists",
                        409,
                        "Already Subscribed",
                        "{$teacher->name} already has an active subscription until {$activeUsage->expires_at?->format('d M Y')}. Only one active subscription is allowed per teacher."
                    );
                }

                $code = $this->findRedeemableCode($payload['activation_code'] ?? '', $currentSchool, 'teacher', lock: true);

                if ($code->expires_at <= now()) {
                    throw new AppException(
                        "Code Expired",
                        409,
                        "Code Expired",
                        "The activation code '{$payload['activation_code']}' has expired. Please use a valid, non-expired code."
                    );
                }

                $expiresAt = $this->teacherExpiresAt();

                $codeUsage = ActivationCodeUsage::create([
                    'school_branch_id' => $currentSchool->id,
                    'activation_code_id' => $code->id,
                    'country_id' => $currentSchool->school->country_id,
                    'activated_at' => now(),
                    'expires_at' => $expiresAt,
                    'actorable_id' => $teacher->id,
                    'actorable_type' => Teacher::class,
                ]);

                return [$teacher, $codeUsage, $expiresAt];
            });
        } catch (UniqueConstraintViolationException $e) {
            throw new AppException(
                "Activation already recorded",
                409,
                "Code Already Used",
                "This code was just redeemed by another request. Refresh and use another unused code.",
                null,
                $e
            );
        }

        // Teachers have no subscription columns; the usage row is their subscription.
        $teacher->notify(new TeacherSubscribedNotification($expiresAt));
        return [
            'message' => 'Teacher account activated successfully.',
            'activation' => $codeUsage,
            'teacher' => Teacher::inBranch($currentSchool->id)->find($teacher->id),
            'expires_at' => $expiresAt,
        ];
    }

    private function teacherExpiresAt(): \Carbon\CarbonInterface
    {
        return now()->addDays(self::TEACHER_ACTIVATION_DAYS);
    }

    /**
     * What activating this teacher would do, for the activation modal: when
     * access would end, why it can't be activated (if it can't) and the
     * teacher's past activations.
     */
    public function previewTeacherActivation(object $currentSchool, string $teacherId): array
    {
        $teacher = Teacher::inBranch($currentSchool->id)
            ->with('currentAvatar')
            ->find($teacherId);
        if (!$teacher) {
            throw new AppException(
                "Teacher Not Found",
                404,
                "Teacher Not Found",
                "The teacher account could not be found. Please ensure it has not been deleted."
            );
        }

        $usages = ActivationCodeUsage::where('actorable_type', Teacher::class)
            ->where('actorable_id', $teacher->id)
            ->where('school_branch_id', $currentSchool->id)
            ->with('activationCode:id,code')
            ->orderByDesc('activated_at')
            ->get();
        $active = $usages->first(fn ($usage) => $usage->expires_at && $usage->expires_at->isFuture());
        $reason = $active ? "Already subscribed until {$active->expires_at?->format('d M Y')}." : null;

        return [
            'teacher' => [
                'id' => $teacher->id,
                'name' => $teacher->name,
                'first_name' => $teacher->first_name,
                'last_name' => $teacher->last_name,
                'username' => $teacher->username,
                'email' => $teacher->email,
                'profile_picture' => $teacher->currentAvatar?->object_key ?? $teacher->profile_picture,
                'profile_picture_url' => $teacher->currentAvatar?->url,
            ],
            'duration_days' => self::TEACHER_ACTIVATION_DAYS,
            'can_activate' => $reason === null,
            'reason' => $reason,
            'starts_at' => $reason === null ? now()->toDateTimeString() : null,
            'expires_at' => $reason === null ? $this->teacherExpiresAt()->toDateTimeString() : null,
            'history' => $usages->map(fn ($usage) => [
                'code' => $usage->activationCode?->code,
                'activated_at' => $usage->activated_at?->toDateTimeString(),
                'expires_at' => $usage->expires_at?->toDateTimeString(),
                'status' => $usage->expires_at && $usage->expires_at->isFuture() ? 'active' : 'expired',
            ])->values(),
        ];
    }
    /**
     * A code of the branch that can still be redeemed for this account type:
     * not used yet (no usage row) and bought for teachers or students.
     *
     * @throws AppException naming why the code cannot be used.
     */
    private function findRedeemableCode(string $codeValue, object $currentSchool, string $accountType, bool $lock = false): ActivationCode
    {
        $code = ActivationCode::where('school_branch_id', $currentSchool->id)
            ->where('code', trim($codeValue))
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->with('activationCodeType:id,type')
            ->withExists('activationCodeUsage as is_used')
            ->first();

        if (!$code) {
            throw new AppException(
                "Activation code not found",
                404,
                "Code Not Found",
                "The activation code '{$codeValue}' does not exist at this school. Check the code and try again."
            );
        }

        if ($code->is_used) {
            throw new AppException(
                "Activation code already used",
                409,
                "Code Already Used",
                "The activation code '{$codeValue}' has already been used. Use another unused code."
            );
        }

        $codeType = $code->activationCodeType?->type;
        if ($codeType !== null && $codeType !== $accountType) {
            throw new AppException(
                "Activation code is for {$codeType}s",
                422,
                "Wrong Code Type",
                "The activation code '{$codeValue}' was bought for {$codeType} accounts and cannot activate a {$accountType} account."
            );
        }

        return $code;
    }
    public function getActivationCodeUsage(object $currentSchool)
    {
        return ActivationCodeUsage::where('school_branch_id', $currentSchool->id)
            ->with(['actorable', 'activationCode'])
            ->get()
            ->map(fn(ActivationCodeUsage $usage) => [
                'id'            => $usage->id,
                'account_type'  => str($usage->actorable_type)
                    ->afterLast('\\')
                    ->lower()
                    ->value() ?: 'unknown',
                'user_name'     => $usage->actorable?->username ?? '—',
                "account_name" => $usage->actorable?->name ?? '—',
                "profile_picture" => $usage->actorable?->profile_picture ?? "-",
                "code" => $usage->activationCode->code ?? '',
                'activated_date' => $usage->activated_at?->toDateTimeString(),
                'expires_at'    => $usage->expires_at?->toDateTimeString(),
                'status'        => $usage->expires_at
                    ? ($usage->expires_at->isFuture() ? 'active' : 'expired')
                    : 'no expiry',
                'created_at' => $usage->created_at ?? null,
                'updated_at' => $usage->updated_at ?? null
            ])
            ->values()
            ->all();
    }
    /**
     * Every student with their subscription: the academic year an activation
     * would be (or was) for, when the current one ends, and a status read
     * from the usages themselves, so an expired subscription shows as
     * expired even though sub_status still says "subscribed".
     */
    public function getStudentActivationStatuses(object $currentSchool)
    {
        $resolver = app(StudentActivationYear::class);
        $students = Student::inBranch($currentSchool->id)
            ->with([
                // Only this branch's activations: one bought in a branch the student left is not theirs here.
                'activationCode' => fn ($query) => $query->where('school_branch_id', $currentSchool->id),
                'activationCode.activationCode', 'activationCode.schoolAcademicYear.systemAcademicYear', 'specialty.level', 'specialty.department', 'currentAvatar',
            ])
            ->get();
        $years = SchoolAcademicYear::where('school_branch_id', $currentSchool->id)
            ->with('systemAcademicYear')
            ->get();

        return $students->map(function (Student $student) use ($resolver, $years) {
            $usages = $student->activationCode->sortByDesc('activated_at');
            $latest = $usages->first();
            $active = $usages->first(fn ($usage) => $usage->expires_at && $usage->expires_at->isFuture());
            $year = $resolver->forStudent($student, $years);
            $activatedForYear = $year && $usages->contains('school_academic_year_id', $year->id);

            return [
                "id" => $student->id,
                "name" => $student->name,
                "first_name" => $student->first_name,
                "last_name" => $student->last_name,
                "username" => $student->username,
                "profile_picture" => $student->currentAvatar?->object_key ?? $student->profile_picture,
                "profile_picture_url" => $student->currentAvatar?->url,
                "department" => $student->specialty?->department?->department_name,
                "specialty" => $student->specialty?->specialty_name,
                "level_name" => $student->specialty?->level?->name,
                "level" => $student->specialty?->level?->level,
                "sub_status" => $active ? 'subscribed' : ($latest ? 'expired' : ($student->sub_status ?? 'pending')),
                "activation_code" => ($active ?? $latest)?->activationCode?->code,
                "activated_at" => ($active ?? $latest)?->activated_at?->toDateTimeString(),
                "expires_at" => ($active ?? $latest)?->expires_at?->toDateTimeString(),
                "subscribed_school_year" => $resolver->label(($active ?? $latest)?->schoolAcademicYear),
                "school_year" => $resolver->label($year),
                "school_year_end" => $year ? substr((string) $year->end_date, 0, 10) : null,
                "can_activate" => $year !== null && !$active && !$activatedForYear,
                "created_at" => $student->created_at,
                "updated_at" => $student->updated_at,
            ];
        });
    }
    public function getStudentSubscriptionDetail(object $currentSchool, string $studentId)
    {
        $student = Student::inBranch($currentSchool->id)
            ->with(['activationCode' => fn ($query) => $query->where('school_branch_id', $currentSchool->id), 'activationCode.activationCode', 'specialty.level'])
            ->find($studentId);
        if (!$student) {
            throw new AppException(
                "Student Not Found",
                404,
                "Student Not Found",
                "The student account could not be found. Please ensure it has not been deleted."
            );
        }
        return [
            "id" => $student->id,
            "name" => $student->name ?? null,
            "first_name" => $student->first_name ?? null,
            "last_name" => $student->last_name ?? null,
            "avatar" => $student->profile_picture ?? null,
            "specialty_name" => $student->specialty->specialty_name,
            "level_name" => $student->specialty->level->name,
            "level" =>   $student->specialty->level->level,
            "sub_status" => $student->sub_status,
            "activation_code" => $student->activationCode->first()->activationCode->code ?? null,
            "created_at" => $student->created_at,
            "updated_at" => $student->updated_at,
        ];
    }
    /**
     * Every teacher with their subscription, its status read from the
     * usages themselves (teachers have no subscription columns).
     */
    public function getTeacherActivationStatuses(object $currentSchool)
    {
        $teachers = Teacher::inBranch($currentSchool->id)
            ->with([
                'activationCode' => fn ($query) => $query->where('school_branch_id', $currentSchool->id),
                'activationCode.activationCode',
                'currentAvatar',
            ])
            ->get();
        return $teachers->map(function (Teacher $teacher) {
            $usages = $teacher->activationCode->sortByDesc('activated_at');
            $latest = $usages->first();
            $active = $usages->first(fn ($usage) => $usage->expires_at && $usage->expires_at->isFuture());
            $shown = $active ?? $latest;

            return [
                "id" => $teacher->id,
                "name" => $teacher->name,
                "username" => $teacher->username,
                "first_name" => $teacher->first_name,
                "last_name" => $teacher->last_name,
                "email" => $teacher->email,
                "profile_picture" => $teacher->currentAvatar?->object_key ?? $teacher->profile_picture,
                "profile_picture_url" => $teacher->currentAvatar?->url,
                "sub_status" => $active ? 'subscribed' : ($latest ? 'expired' : 'pending'),
                "activation_code" => $shown?->activationCode?->code,
                "activated_at" => $shown?->activated_at?->toDateTimeString(),
                "expires_at" => $shown?->expires_at?->toDateTimeString(),
                "can_activate" => !$active,
                'created_at' => $teacher->created_at,
                'updated_at' => $teacher->updated_at,
            ];
        });
    }
    public function getTeacherSubscriptionDetail(object $currentSchool, string $teacherId)
    {
        $teacher = Teacher::inBranch($currentSchool->id)
            ->with([
                'activationCode' => fn ($query) => $query->where('school_branch_id', $currentSchool->id),
                'activationCode.activationCode',
            ])
            ->find($teacherId);
        if (!$teacher) {
            throw new AppException(
                "Teacher Not Found",
                404,
                "Teacher Not Found",
                "The teacher account could not be found. Please ensure it has not been deleted."
            );
        }
        return [
            "id" => $teacher->id,
            "name" => $teacher->name,
            "first_name" => $teacher->first_name,
            "last_name" => $teacher->last_name,
            "avatar" => $teacher->profile_picture ?? null,
            "sub_status" => $teacher->sub_status,
            "activation_code" => $teacher->activationCode->first()->activationCode->code ?? null,
            'created_at' => $teacher->created_at,
            'updated_at' => $teacher->updated_at
        ];
    }
}
