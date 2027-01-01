<?php

namespace App\Models;

use App\Models\Student\StudentEnrollment;

use App\Models\AcademicYear\SchoolAcademicYear;
use App\Models\Asset\SchoolAdminAvatar;
use App\Models\Asset\SchoolEventImage;
use App\Models\Asset\StudentAvatar;
use App\Models\Asset\TeacherAvatar;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Model;
use App\Models\Country;
use App\Models\Graduation\GraduationBatch;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Schoolbranches extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'school_id',
        'name',
        'address',
        'city',
        'state',
        'postal_code',
        'phone_one',
        'phone_two',
        'semester_count',
        'email',
        "website",
        'final_semester',
        'abbreviation'
    ];

    protected $cast = [
        'semester_count' => 'integer',
    ];
    public $keyType = 'string';
    public $table = 'school_branches';
    public $incrementing = false;

    public function teacherAvatars(): HasMany
    {
        return $this->hasMany(TeacherAvatar::class, 'school_branch_id');
    }
    public function studentAvatars(): HasMany
    {
        return $this->hasMany(StudentAvatar::class, 'school_branch_id');
    }
    public function schoolEventAssets(): HasMany
    {
        return $this->hasMany(SchoolEventImage::class, 'school_branch_id');
    }
    public function schoolAdminAvatar(): HasMany
    {
        return $this->hasMany(SchoolAdminAvatar::class, 'school_branch_id');
    }
    public function graduationBatch(): HasMany
    {
        return $this->hasMany(GraduationBatch::class, 'school_branch_id');
    }
    public function schoolAcademicYear(): HasMany
    {
        return $this->hasMany(SchoolAcademicYear::class, 'school_branch_id');
    }
    public function schoolSemester(): HasMany
    {
        return $this->hasMany(SchoolSemester::class, 'school_branch_id');
    }
    public function subscriptionUsage(): HasMany
    {
        return $this->hasMany(SubscriptionUsage::class, 'school_branch_id');
    }
    public function affiliateCommission(): HasMany
    {
        return $this->hasMany(AffiliateCommission::class);
    }
    public function activationCode(): HasMany
    {
        return $this->hasMany(ActivationCode::class);
    }
    public function schoolTransaction(): HasMany
    {
        return $this->hasMany(SchoolTransaction::class);
    }
    public function halls(): HasMany
    {
        return $this->hasMany(Hall::class);
    }
    public function announcementCategory(): HasMany
    {
        return $this->hasMany(AnnouncementCategory::class, 'school_branch_id');
    }

    public function announcement(): HasMany
    {
        return $this->hasMany(Announcement::class, 'school_branch_id');
    }
    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function examResit(): HasMany
    {
        return $this->hasMany(ResitExam::class);
    }
    public function schoolBranchApiKey(): BelongsTo
    {
        return $this->belongsTo(SchoolBranchApiKey::class, 'school_branch_id');
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }
    public function courses(): HasMany
    {
        return $this->hasMany(Courses::class);
    }

    public function department(): HasMany
    {
        return $this->hasMany(Department::class);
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
        return $this->hasMany(Marks::class);
    }

    public function parents(): HasMany
    {
        return $this->hasMany(Parents::class);
    }

    public function schooladmin(): HasMany
    {
        return $this->hasMany(Schooladmin::class, 'school_branch_id');
    }
    public function specialty(): HasMany
    {
        return $this->hasMany(Specialty::class);
    }

    /** The students enrolled in the branch now (active or suspended). */
    public function student(): BelongsToMany
    {
        return $this->belongsToMany(Student::class, 'student_enrollments', 'school_branch_id', 'student_id')
            ->wherePivotIn('enrollment_status', StudentEnrollment::CURRENT)
            ->withPivot(['id', 'enrollment_status', 'enrolled_at']);
    }

    /** Every enrolment in the branch, current and ended. */
    public function studentEnrollments(): HasMany
    {
        return $this->hasMany(StudentEnrollment::class, 'school_branch_id');
    }

    /** The teachers working in the branch now. */
    public function teacher(): BelongsToMany
    {
        return $this->belongsToMany(Teacher::class, 'teacher_school_branches', 'school_branch_id', 'teacher_id')
            ->withPivot(['id', 'status', 'joined_at'])
            ->wherePivotNull('left_at');
    }

    public function schoolBranchSetting(): HasMany
    {
        return $this->hasMany(SchoolBranchSetting::class);
    }

    public function schoolSubscription(): HasMany
    {
        return $this->hasMany(SchoolSubscription::class, 'school_branch_id');
    }

    public function elections(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Election\Election::class, 'school_branch_id');
    }
}
