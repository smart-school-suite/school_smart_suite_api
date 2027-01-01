<?php

namespace App\Models;

use App\Models\AcademicYear\SchoolAcademicYear;
use App\Models\Asset\StudentAvatar;
use App\Models\Badge\UserBadge;
use App\Models\Graduation\GraduationRecord;
use App\Traits\Currency;
use App\Models\Exam\ExamCandidate;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Spatie\Permission\Traits\HasRoles;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasPermissions;
use App\Models\Announcement\AnnouncementRecipient;
use App\Models\OTP;
use App\Models\Job\SystemJob;
use App\Models\Promotion\StudentPromotionRecord;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\HasOne;
use App\Models\Student\StudentEnrollment;
use App\Models\Student\StudentTransferRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use App\Models\SchoolEvent\SchoolEventInvitee;
use App\Models\SchoolEvent\SchoolEventLike;


use App\Models\Election\Concerns\ParticipatesInElections;

/**
 * Who a student is. Where they study is in student_enrollments: one row per
 * period of study, in one branch, academic year and specialty. A transfer ends
 * an enrolment and starts another; the student and their records stay as they
 * are.
 *
 * `school_branch_id` is not a column of `students`: it is the branch of the
 * enrolment the student was loaded for (inBranch(), enterEnrollment()), else of
 * their current enrolment. Change it through the enrolments.
 *
 * Authenticatable like Schooladmin, so a student is a real auth user: Sanctum,
 * Auth::setUser/actingAs and authorization ($student->can()) work as for admins.
 */
class Student extends Authenticatable
{
    use HasFactory,  HasApiTokens, Notifiable, HasRoles, HasPermissions, Currency, HasUuids, ParticipatesInElections;
    protected $fillable = [
        'name',
        'first_name',
        'last_name',
        'username',
        'DOB',
        'gender_id',
        'phone',
        'specialty_id',
        'school_academic_year_id',
        'guardian_id',
        'student_batch_id',
        'account_status',
        'payment_format',
        'dropout_status',
        'email',
        'password',
        "sub_status",
        'relationship_id',
        'student_source_id',
        'matricule',
    ];
    protected $hidden = [
        'password',
        'remember_token',
    ];

    public $keyType = 'string';
    public $table = 'students';
    public $incrementing = false;

    protected static function booted(): void
    {
        // An admin correcting the specialty or academic year corrects the current enrolment with it.
        // Moves (promotion, transfer) go through StudentEnrollmentService, which saves quietly.
        static::updated(function (Student $student) {
            if ($student->wasChanged(['specialty_id', 'school_academic_year_id'])) {
                app(\App\Services\Student\StudentEnrollmentService::class)->syncCurrent($student);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'dropout_status' => 'boolean'
        ];
    }

    public function schoolEventInvitee()
    {
        return $this->morphMany(SchoolEventInvitee::class, 'inviteeable', 'actorable_type', 'actorable_id');
    }
    public function schoolEventLike()
    {
        return $this->morphMany(SchoolEventLike::class, 'likeable');
    }
    /** The avatar in use: replaced avatars stay in the table with is_current = false. */
    public function currentAvatar(): HasOne
    {
        return $this->hasOne(StudentAvatar::class, 'student_id')->ofMany(
            ['created_at' => 'max', 'id' => 'max'],
            fn ($query) => $query->where('is_current', true)
        );
    }
    public function graduationRecord(): HasMany
    {
        return $this->hasMany(GraduationRecord::class, 'student_id');
    }
    public function studentPromotionRecord(): HasMany
    {
        return $this->hasMany(StudentPromotionRecord::class, 'student_id');
    }
    public function relationship(): BelongsTo
    {
        return $this->belongsTo(StudentParentRelationship::class, 'relationship_id');
    }
    public function systemJob(): MorphMany
    {
        return $this->morphMany(SystemJob::class, 'initiatedBy');
    }
    public function gender(): BelongsTo
    {
        return $this->belongsTo(Gender::class, 'gender_id');
    }

    public function studentSource(): BelongsTo
    {
        return $this->belongsTo(StudentSource::class, 'student_source_id');
    }
    public function routeNotificationForFcm()
    {
        return $this->devices()->pluck('device_token')->toArray();
    }
    public function studentAnnouncement(): HasMany
    {
        return $this->hasMany(StudentAnnouncement::class);
    }
    public function resitCandidates(): HasMany
    {
        return $this->hasMany(ResitCandidates::class, 'resit_id');
    }
    public function devices()
    {
        return $this->morphMany(UserDevices::class, 'devicesable');
    }

    public function studentResults(): HasMany
    {
        return $this->hasMany(StudentResults::class);
    }
    public function passwordResetTokens()
    {
        return $this->morphMany(PasswordResetToken::class, 'actorable');
    }
    public function feeWaiver(): HasMany
    {
        return $this->hasMany(FeeWaiver::class, 'student_id');
    }

    public function otp()
    {
        return $this->morphMany(OTP::class, 'actorable');
    }

    public function userBadge()
    {
        return $this->morphMany(UserBadge::class, 'actorable');
    }

    public function activationCode(): MorphMany
    {
        return $this->morphMany(ActivationCodeUsage::class, 'actorable');
    }

    public function additionalFees(): HasMany
    {
        return $this->hasMany(AdditionalFees::class, 'student_id');
    }

    public function registrationFee(): HasMany
    {
        return $this->hasMany(RegistrationFee::class, 'student_id');
    }

    public function tuitionFees(): HasMany
    {
        return $this->hasMany(TuitionFees::class, 'student_id');
    }
    public function otps()
    {
        return $this->morphMany(OTP::class, 'otpable');
    }
    public function courses(): HasMany
    {
        return $this->hasMany(Courses::class);
    }

    public function exams(): HasMany
    {
        return $this->hasMany(Exams::class);
    }

    public function feepayment(): HasMany
    {
        return $this->hasMany(Feepayment::class);
    }

    public function marks(): HasMany
    {
        return $this->hasMany(Marks::class, 'student_id');
    }

    public function guardian(): BelongsTo
    {
        return $this->belongsTo(Parents::class, 'guardian_id');
    }




    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    /** The branch of the enrolment the student was loaded for (see the class comment). */
    public function schoolbranches(): BelongsTo
    {
        return $this->belongsTo(Schoolbranches::class, 'school_branch_id');
    }

    /** Every enrolment of the student, oldest first. */
    public function enrollments(): HasMany
    {
        return $this->hasMany(StudentEnrollment::class)->orderBy('enrolled_at')->orderBy('created_at');
    }

    /** Requests to transfer the student to another branch, newest first. */
    public function transferRequests(): HasMany
    {
        return $this->hasMany(StudentTransferRequest::class)->latest();
    }

    /** The enrolment the student studies under now (active or suspended), if any. */
    public function currentEnrollment(): HasOne
    {
        return $this->hasOne(StudentEnrollment::class, 'current_student_id');
    }

    /**
     * The branch the student was loaded for, else that of their current
     * enrolment. Null for a student with no current enrolment.
     */
    protected function schoolBranchId(): Attribute
    {
        return Attribute::get(fn($value, array $attributes) => array_key_exists('school_branch_id', $attributes)
            ? $attributes['school_branch_id']
            : $this->currentEnrollment?->school_branch_id);
    }

    /**
     * The students enrolled in a branch now (active or suspended), each with
     * `school_branch_id`, `student_enrollment_id` and `enrollment_status` from
     * that enrolment. Pass $statuses to include ended enrolments too; a
     * student is then listed once per matching enrolment.
     */
    public function scopeInBranch(Builder $query, string $branchId, array $statuses = StudentEnrollment::CURRENT): Builder
    {
        $enrollment = StudentEnrollment::query()
            ->where('school_branch_id', $branchId)
            ->whereIn('enrollment_status', $statuses)
            ->select(['student_id as enrolled_student_id', 'school_branch_id', 'id as student_enrollment_id', 'enrollment_status']);

        if (empty($query->getQuery()->columns)) {
            $query->select('students.*');
        }

        return $query
            ->addSelect(['branch_enrollment.school_branch_id', 'branch_enrollment.student_enrollment_id', 'branch_enrollment.enrollment_status'])
            ->joinSub($enrollment, 'branch_enrollment', 'branch_enrollment.enrolled_student_id', '=', 'students.id');
    }

    /**
     * Like inBranch(), without adding columns or rows: for counts, subqueries
     * and relation constraints (withCount, whereHas).
     */
    public function scopeEnrolledIn(Builder $query, string $branchId, array $statuses = StudentEnrollment::CURRENT): Builder
    {
        return $query->whereExists(fn($sub) => $sub->from('student_enrollments')
            ->whereColumn('student_enrollments.student_id', $query->qualifyColumn('id'))
            ->where('student_enrollments.school_branch_id', $branchId)
            ->whereIn('student_enrollments.enrollment_status', $statuses));
    }

    /** Puts a loaded student in one of their enrolments, without marking the model as changed. */
    public function enterEnrollment(StudentEnrollment $enrollment): static
    {
        $this->setAttribute('school_branch_id', $enrollment->school_branch_id);
        $this->setAttribute('student_enrollment_id', $enrollment->id);
        $this->setAttribute('enrollment_status', $enrollment->enrollment_status);
        $this->syncOriginalAttributes(['school_branch_id', 'student_enrollment_id', 'enrollment_status']);

        return $this->unsetRelation('schoolbranches');
    }

    /**
     * Saves only real columns: the enrolment values set by inBranch() or
     * enterEnrollment() are never written to `students`.
     */
    protected function performUpdate(\Illuminate\Database\Eloquent\Builder $query)
    {
        $this->syncOriginalAttributes(array_intersect(self::ENROLLMENT_ATTRIBUTES, array_keys($this->attributes)));

        return parent::performUpdate($query);
    }

    /** What inBranch() and enterEnrollment() add to a student; not columns of `students`. */
    public const ENROLLMENT_ATTRIBUTES = ['school_branch_id', 'student_enrollment_id', 'enrollment_status'];

    public function specialty(): BelongsTo
    {
        return $this->belongsTo(Specialty::class, 'specialty_id');
    }

    public function resitResults(): HasMany
    {
        return $this->hasMany(ResitResults::class);
    }
    public function schoolAcademicYear(): BelongsTo
    {
        return $this->belongsTo(SchoolAcademicYear::class, 'school_academic_year_id');
    }

    public function studentBatch(): BelongsTo
    {
        return $this->belongsTo(Studentbatch::class, 'student_batch_id');
    }

    public function studentresit(): HasMany
    {
        return $this->hasMany(Studentresit::class);
    }

    public function announcementRecipient()
    {
        return $this->morphMany(AnnouncementRecipient::class, 'recipient');
    }

    public function examCandidate(): HasMany
    {
        return $this->hasMany(ExamCandidate::class, 'student_id');
    }
}
