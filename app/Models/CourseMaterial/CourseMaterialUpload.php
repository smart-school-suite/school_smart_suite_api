<?php

namespace App\Models\CourseMaterial;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One upload of a course material. Its states are changed only by MaterialUploads and MaterialCleanup. */
class CourseMaterialUpload extends Model
{
    use HasUuids;

    /** Waiting for the file, or for the app to say it was sent. */
    public const PENDING = 'pending';

    /** The file is being checked, since claimed_at. */
    public const VERIFYING = 'verifying';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    public const EXPIRED = 'expired';

    protected $table = 'course_material_uploads';

    protected $guarded = ['*'];

    protected $hidden = ['upload_key', 'object_key'];

    protected $casts = [
        'publish' => 'boolean',
        'size_bytes' => 'integer',
        'claimed_at' => 'datetime',
        'expires_at' => 'datetime',
        'completed_at' => 'datetime',
        'cleaned_at' => 'datetime',
    ];

    public $incrementing = false;

    public $keyType = 'string';
}
