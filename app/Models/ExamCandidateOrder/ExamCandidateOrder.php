<?php

namespace App\Models\ExamCandidateOrder;

use App\Models\Exam\Exam;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How an exam's candidates were put in order for its halls (see ExamCandidateOrderService). */
class ExamCandidateOrder extends Model
{
    use HasUuids;

    public const METHOD_ALPHABETICAL = 'alphabetical';
    public const METHOD_RANDOM = 'random';
    public const METHODS = [self::METHOD_ALPHABETICAL, self::METHOD_RANDOM];

    protected $fillable = ['exam_id', 'school_branch_id', 'method', 'candidate_count'];

    protected $casts = ['candidate_count' => 'integer'];

    public $incrementing = false;
    public $keyType = 'string';
    public $table = 'exam_candidate_orders';

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class, 'exam_id');
    }
}
