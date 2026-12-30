<?php

namespace App\Models\CourseMaterial;

use App\Models\AcademicYear\SystemAcademicYear;
use App\Models\Courses;
use App\Models\Schoolbranches;
use App\Models\Teacher;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A document a teacher shares with the classes of a course. Its file never changes. */
class CourseMaterial extends Model
{
    use HasUuids, SoftDeletes;

    public const DRAFT = 'draft';

    public const PUBLISHED = 'published';

    protected $table = 'course_materials';

    // Only what a teacher may edit; the rest is set by MaterialUploads.
    protected $fillable = ['title', 'description'];

    protected $hidden = ['object_key'];

    protected $casts = [
        'size_bytes' => 'integer',
        'published_at' => 'datetime',
        'file_deleted_at' => 'datetime',
    ];

    public $incrementing = false;

    public $keyType = 'string';

    /** Students keep seeing the first time it was shared. */
    public function setPublished(bool $published): self
    {
        $this->status = $published ? self::PUBLISHED : self::DRAFT;
        if ($published) {
            $this->published_at ??= now();
        }

        return $this;
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Courses::class, 'course_id');
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class, 'teacher_id');
    }

    public function schoolBranch(): BelongsTo
    {
        return $this->belongsTo(Schoolbranches::class, 'school_branch_id');
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(SystemAcademicYear::class, 'system_academic_year_id');
    }
}
