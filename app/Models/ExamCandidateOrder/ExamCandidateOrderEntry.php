<?php

namespace App\Models\ExamCandidateOrder;

use App\Models\Exam\ExamCandidate;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A candidate's place in their exam's hall order. */
class ExamCandidateOrderEntry extends Model
{
    use HasUuids;

    protected $fillable = ['exam_id', 'candidate_id', 'position', 'school_branch_id'];

    protected $casts = ['position' => 'integer'];

    public $incrementing = false;
    public $keyType = 'string';
    public $table = 'exam_candidate_order_entries';

    public function candidate(): BelongsTo
    {
        return $this->belongsTo(ExamCandidate::class, 'candidate_id');
    }
}
