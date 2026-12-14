<?php

namespace App\Models;

use App\Models\Announcement\AnnouncementRecipient;
use App\Models\Asset\SchoolAdminAvatar;
use App\Models\ExamTimetable\ExamInvigilator;
use App\Models\SchoolEvent\SchoolEventInvitee;
use App\Models\SchoolEvent\SchoolEventLike;
use App\Traits\Currency;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use Spatie\Permission\Traits\HasPermissions;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Notifications\Notifiable;
use App\Models\Job\SystemJob;
use App\Models\OTP;
use App\Models\Promotion\PromotionRun;
use App\Models\Promotion\StudentPromotionRecord;
use App\Models\SchoolEvent\SchoolEventAuthor;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\HasOne;

use App\Models\Election\Concerns\ParticipatesInElections;

class Schooladmin extends Authenticatable
{
    use HasFactory, HasApiTokens, HasRoles, HasPermissions, Notifiable, Currency, HasUuids, ParticipatesInElections;

    protected $fillable = [
        'name',
        'first_name',
        'last_name',
        'username',
        'email',
        'password',
        'address',
        'school_branch_id',
        'status',
        'gender_id',
        'phone'
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    public $keyType = 'string';
    public $incrementing = false;
    public $table = 'school_admins';
    protected $authTokenColumn = 'token';

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
        ];
    }

    public function currentAvatar(): HasOne
    {
        return $this->hasOne(SchoolAdminAvatar::class, 'school_admin_id')->ofMany(
            ['created_at' => 'max', 'id' => 'max'],
            fn ($query) => $query->where('is_current', true)
        );
    }
    public function gender(): BelongsTo
    {
        return $this->belongsTo(Gender::class, 'gender_id');
    }
    public function systemJob(): MorphMany
    {
        return $this->morphMany(SystemJob::class, 'initiatedBy');
    }
    public function routeNotificationForFcm()
    {
        return $this->devices()->pluck('device_token')->toArray();
    }

    public function getMorphClass()
    {
        return static::class;
    }

    public function promotionReviewAuthor(): MorphMany
    {
        return $this->morphMany(StudentPromotionRecord::class, 'authorable');
    }
    public function promotionRunAuthor(): MorphMany
    {
        return $this->morphMany(PromotionRun::class, 'authorable');
    }


    public function schoolAdminAnnouncement(): HasMany
    {
        return $this->hasMany(SchoolAdminAnnouncement::class);
    }
    public function devices()
    {
        return $this->morphMany(UserDevices::class, 'devicesable');
    }
    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class, 'school_branch_id');
    }
    public function examInvigilator()
    {
        return $this->morphMany(ExamInvigilator::class, 'invigilatable');
    }
    public function passwordResetTokens()
    {
        return $this->morphMany(PasswordResetToken::class, 'actorable');
    }
    public function otp()
    {
        return $this->morphMany(OTP::class, 'actorable');
    }
    public function announcementAuthor(): MorphMany
    {
        return $this->morphMany(AnnouncementAuthor::class, 'authorable');
    }
    public function schoolEventAuthor(): MorphMany
    {
        return $this->morphMany(SchoolEventAuthor::class, 'autorable', 'actorable_type', 'actorable_id');
    }
    public function schoolEventInvitee()
    {
        return $this->morphMany(SchoolEventInvitee::class, 'inviteeable', 'actorable_type', 'actorable_id');
    }
    public function schoolEventLike()
    {
        return $this->morphMany(SchoolEventLike::class, 'likeable');
    }
    public function announcementRecipient()
    {
        return $this->morphMany(AnnouncementRecipient::class, 'recipient');
    }
    public function announcementAudience()
    {
        return $this->morphMany(AnnouncementAudience::class, 'audienceable');
    }
}
