<?php

namespace App\Models;

use App\Models\Course\JointCourseSlot;
use App\Models\ExamTimetable\ExamInvigilator;
use App\Models\Job\SystemJob;
use App\Models\SemesterTimetable\SemesterTimetableSlot;
use App\Models\OTP;
use App\Models\Teacher\TeacherSchoolBranch;
use App\Models\Teacher\TeacherSpecialty;
use App\Traits\Currency;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Spatie\Permission\Traits\HasRoles;
use Spatie\Permission\Traits\HasPermissions;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\Announcement\AnnouncementRecipient;
use App\Models\Asset\TeacherAvatar;
use App\Models\Exam\ExamResultPublication;
use Illuminate\Database\Eloquent\Relations\HasOne;
use App\Models\SchoolEvent\SchoolEventInvitee;
use App\Models\SchoolEvent\SchoolEventLike;

use App\Models\Election\Concerns\ParticipatesInElections;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Who a teacher is. Where they work is in teacher_school_branches: a teacher
 * can work in several branches, and be active in one and inactive in another.
 *
 * A teacher loaded for one branch (inBranch() or enterBranch()) also carries
 * `school_branch_id` and `status`, their status in that branch. These are not
 * columns of `teachers`: change them through the membership.
 */
class Teacher extends Authenticatable
{
    use HasFactory, HasApiTokens, Notifiable, HasRoles, HasPermissions, Currency, HasUuids, ParticipatesInElections;

    protected $fillable = [
        'email',
        'name',
        'phone',
        'first_name',
        'last_name',
        'address',
        'username',
        'password',
        'gender_id',
    ];

    protected $hidden = [
        'password',
    ];

    public $keyType = 'string';
    public $incrementing = false;
    public $table = 'teachers';
    protected $authTokenColumn = 'token';

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
        ];
    }

    public function currentAvatar(): HasOne
    {
        return $this->hasOne(TeacherAvatar::class, 'teacher_id')->ofMany(
            ['created_at' => 'max', 'id' => 'max'],
            fn ($query) => $query->where('is_current', true)
        );
    }
    public function examPublicationAuthor()
    {
        return $this->morphMany(ExamResultPublication::class, 'authorable');
    }
    public function examInvigilator()
    {
        return $this->morphMany(ExamInvigilator::class, 'invigilatable');
    }
    public function systemJob(): MorphMany
    {
        return $this->morphMany(SystemJob::class, 'initiatedBy');
    }
    public function jointCourseSlot(): HasMany
    {
        return $this->hasMany(JointCourseSlot::class);
    }
    public function activationCode(): MorphMany
    {
        return $this->morphMany(ActivationCodeUsage::class, 'actorable');
    }
    public function routeNotificationForFcm()
    {
        return $this->devices()->pluck('device_token')->toArray();
    }
    public function teacherAnnouncement(): HasMany
    {
        return $this->hasMany(TeacherAnnouncement::class);
    }
    public function teacherCoursePreference(): HasMany
    {
        return $this->hasMany(TeacherCoursePreference::class, 'teacher_id');
    }
    public function otp()
    {
        return $this->morphMany(OTP::class, 'actorable');
    }


    public function instructorAvailability(): HasMany
    {
        return $this->hasMany(InstructorAvailability::class);
    }
    public function devices()
    {
        return $this->morphMany(UserDevices::class, 'devicesable');
    }
    public function passwordResetTokens()
    {
        return $this->morphMany(PasswordResetToken::class, 'actorable');
    }

    /** Every branch the teacher works or worked in, with when and their status there. */
    public function memberships(): HasMany
    {
        return $this->hasMany(TeacherSchoolBranch::class, 'teacher_id');
    }

    /** The branches the teacher works in now. */
    public function currentBranches(): BelongsToMany
    {
        return $this->belongsToMany(Schoolbranches::class, 'teacher_school_branches', 'teacher_id', 'school_branch_id')
            ->withPivot(['id', 'status', 'joined_at'])
            ->withTimestamps()
            ->wherePivotNull('left_at');
    }

    /**
     * The teachers working in a branch, each with their `school_branch_id`
     * and `status` in it. With $status, only those active (or inactive) there.
     */
    public function scopeInBranch(Builder $query, string $branchId, ?string $status = null): Builder
    {
        $membership = TeacherSchoolBranch::query()
            ->current()
            ->where('school_branch_id', $branchId)
            ->when($status !== null, fn(Builder $q) => $q->where('status', $status))
            ->select(['teacher_id as branch_teacher_id', 'school_branch_id', 'status']);

        return $query
            ->select(['teachers.*', 'branch_membership.school_branch_id', 'branch_membership.status'])
            ->joinSub($membership, 'branch_membership', 'branch_membership.branch_teacher_id', '=', 'teachers.id');
    }

    /**
     * Like inBranch(), with what the teacher has in that branch only: their
     * specialties, courses, levels and qualifications belong to a branch, and
     * another branch's must not be shown.
     *
     * @param array<int, string> $relations of specialties, levels, qualifications, teacherCoursePreference, teacherSpecialty
     */
    public function scopeWithBranchData(Builder $query, string $branchId, array $relations): Builder
    {
        return $query->with(self::branchData($branchId, $relations));
    }

    /** @return array<string, \Closure> eager loads limited to one branch (see scopeWithBranchData) */
    public static function branchData(string $branchId, array $relations): array
    {
        return collect($relations)->mapWithKeys(fn(string $relation) => [
            $relation => fn($query) => $query->where(
                ($query instanceof BelongsToMany ? $query->getTable() : $query->getRelated()->getTable()) . '.school_branch_id',
                $branchId
            ),
        ])->all();
    }

    /** Sets which of their branches a loaded teacher is acting in, without marking the model as changed. */
    public function enterBranch(TeacherSchoolBranch $membership): static
    {
        $this->setAttribute('school_branch_id', $membership->school_branch_id);
        $this->setAttribute('status', $membership->status);
        $this->syncOriginalAttributes(['school_branch_id', 'status']);

        return $this->unsetRelation('schoolbranches');
    }

    /** The branch this teacher was loaded for (see enterBranch()). */
    public function schoolbranches(): BelongsTo
    {
        return $this->belongsTo(Schoolbranches::class, 'school_branch_id');
    }

    public function teacherSpecialty(): HasMany
    {
        return $this->hasMany(TeacherSpecialty::class, 'teacher_id');
    }
    public function courses(): HasMany
    {
        return $this->hasMany(Courses::class);
    }
    public function schoolEventInvitee()
    {
        return $this->morphMany(SchoolEventInvitee::class, 'inviteeable', 'actorable_type', 'actorable_id');
    }
    public function schoolEventLike()
    {
        return $this->morphMany(SchoolEventLike::class, 'likeable');
    }
    public function announcementAudience()
    {
        return $this->morphMany(AnnouncementAudience::class, 'audienceable');
    }

    public function gender(): BelongsTo
    {
        return $this->belongsTo(Gender::class, "gender_id");
    }

    public function semesterTimetableSlot(): HasMany
    {
        return $this->hasMany(SemesterTimetableSlot::class);
    }

    public function announcementRecipient()
    {
        return $this->morphMany(AnnouncementRecipient::class, 'recipient');
    }

    public function specialties()
    {
        return $this->belongsToMany(
            Specialty::class,
            'teacher_specialty_preferences',
            'teacher_id',
            'specialty_id'
        )->using(TeacherSpecialty::class)
            ->withPivot(['id', 'school_branch_id'])
            ->withTimestamps();
    }
    public function qualifications()
    {
        return $this->belongsToMany(
            Qualification::class,
            'teacher_qualifications',
            'teacher_id',
            'qualification_id'
        )->using(TeacherQualification::class)
            ->withPivot([
                'id',
                'school_branch_id',
                'field_of_study',
                'year',
                'institution'
            ])
            ->withTimestamps();
    }

    public function levels()
    {
        return $this->belongstoMany(
            Educationlevels::class,
            'teacher_levels',
            'teacher_id',
            'level_id'
        )->using(TeacherLevel::class)
            ->withPivot(['id', 'school_branch_id'])
            ->withTimestamps();
    }
}
