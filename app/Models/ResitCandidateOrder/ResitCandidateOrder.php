<?php

namespace App\Models\ResitCandidateOrder;

use App\Models\ResitExam;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How a resit exam's students were put in order for its halls (see
 * ResitCandidateOrderService). The methods are ExamCandidateOrder's.
 */
class ResitCandidateOrder extends Model
{
    use HasUuids;

    protected $fillable = ['resit_exam_id', 'school_branch_id', 'method', 'candidate_count'];

    protected $casts = ['candidate_count' => 'integer'];

    public $incrementing = false;
    public $keyType = 'string';
    public $table = 'resit_candidate_orders';

    public function resitExam(): BelongsTo
    {
        return $this->belongsTo(ResitExam::class, 'resit_exam_id');
    }
}
