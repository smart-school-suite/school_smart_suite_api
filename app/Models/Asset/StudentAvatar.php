<?php

namespace App\Models\Asset;

use App\Models\Schoolbranches;
use App\Models\Student;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Throwable;

class StudentAvatar extends Model
{
    use HasUuids, HasFactory;
    protected $fillable = [
        'object_key',
        'mime_type',
        'size_bytes',
        'height',
        'width',
        'is_current',
        'created_at',
        'replaced_at',
        'school_branch_id',
        'student_id'
    ];

    protected $casts = [
        'is_current' => "boolean",
        'replaced_at' => "datetime",
        'size_bytes' => "integer",
        'height' => 'integer',
        'width' => 'integer',
    ];

    /** The app shows the picture from this URL, as for school admin avatars. */
    protected $appends = ['url'];

    const UPDATED_AT = null;
    public $incrementing = false;
    public $table = "student_avatars";
    public $keyType = 'string';

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function schoolBranch(): BelongsTo
    {
        return $this->belongsTo(Schoolbranches::class, 'school_branch_id');
    }

    public function getUrlAttribute(): ?string
    {
        if (!$this->object_key) {
            return null;
        }

        try {
            $disk = Storage::disk('r2');

            if (config('filesystems.disks.r2.url')) {
                return $disk->url($this->object_key);
            }

            return $disk->temporaryUrl(
                $this->object_key,
                now()->addMinutes((int) config('filesystems.disks.r2.signed_url_minutes', 60))
            );
        } catch (Throwable $exception) {
            report($exception);
            return null;
        }
    }
}
