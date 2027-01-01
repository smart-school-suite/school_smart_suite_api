<?php

namespace App\Models\Exam;

use App\Models\Exam\Exam;
use App\Models\Student;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExamCandidate extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'student_id',
        'exam_id',
        'school_branch_id'
    ];

    public $table = 'exam_candidates';
    public $keyType = 'string';
    public $incrementing = false;

    protected $casts = ['pending_courses' => 'integer'];

    /** Has every mark the exam asks for. Teachers mark course by course, so having some is not enough. */
    public function isEvaluated(): bool
    {
        return ! $this->pending_courses && $this->examScores->isNotEmpty();
    }

    /** Candidates with every mark in: the query form of isEvaluated(). */
    public function scopeEvaluated(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('pending_courses')->orWhere('pending_courses', 0))
            ->whereHas('examScores');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function examScores(): HasMany
    {
        return $this->hasMany(ExamScore::class, 'candidate_id');
    }
    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class, 'exam_id');
    }
}
