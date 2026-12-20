<?php

namespace App\Models;

use App\Models\Exam\Exam;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

class Examtype extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'semester_id',
        'exam_name',
        'semester',
        'status',
        'type',
        'program_name',
        'description'
    ];


    public $incrementing = false;
    public $keyType = 'string';
    public $table = 'exam_types';

    public function resitExam(): HasMany
    {
        return $this->hasMany(ResitExam::class, "exam_type_id");
    }
    public function semesters(): BelongsTo
    {
        return $this->belongsTo(Semester::class, 'semester_id');
    }

    public function exams(): HasMany
    {
        return $this->hasMany(Exams::class, 'exam_type_id');
    }

    public function exam(): HasMany
    {
        return $this->hasMany(Exam::class, 'exam_type_id');
    }

    public function resitExamRef(): HasMany
    {
        return $this->hasMany(ResitExamRef::class);
    }

    /** The End of Year Resit: one resit for every semester of the academic year. */
    public function isEndOfYearResit(): bool
    {
        return \App\Services\Resit\ResitExamBuilder::isEndOfYearType($this);
    }

    /**
     * The semester to show for the type: its semester's name, or "End of
     * Year" for the End of Year Resit (stored against the last semester).
     */
    public function semesterLabel(): ?string
    {
        return $this->isEndOfYearResit() ? 'End of Year' : $this->semesters?->name;
    }
}
