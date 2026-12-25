<?php

namespace App\Models\ResitCandidateOrder;

use App\Models\Student;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A resit student's place in their resit exam's hall order. */
class ResitCandidateOrderEntry extends Model
{
    use HasUuids;

    protected $fillable = ['resit_exam_id', 'student_id', 'position', 'school_branch_id'];

    protected $casts = ['position' => 'integer'];

    public $incrementing = false;
    public $keyType = 'string';
    public $table = 'resit_candidate_order_entries';

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }
}
