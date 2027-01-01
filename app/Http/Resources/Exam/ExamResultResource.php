<?php

namespace App\Http\Resources\Exam;

use App\Services\Exam\ExamResultPublishPolicy;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ExamResultResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $now = now();
        $startDate = $this->start_date;
        $endDate = $this->end_date;

        if ($now->lt($startDate)) {
            $status = 'upcoming';
        } elseif ($now->between($startDate, $endDate)) {
            $status = 'active';
        } else {
            $status = 'finished';
        }

        $candidates = $this->examCandidate ?? collect();
        $totalCandidates = $candidates->count();

        $evaluatedCount = $candidates->filter(function ($candidate) {
            return $candidate->isEvaluated();
        })->count();

        $notEvaluatedCount = $totalCandidates - $evaluatedCount;

        $isReadyToPublish = $totalCandidates > 0 && $evaluatedCount === $totalCandidates;

        // The school's "Publish Results Before Every Candidate Is Evaluated", read once per request.
        $beforeFullEvaluation = $request->attributes->get(ExamResultPublishPolicy::KEY);
        if ($beforeFullEvaluation === null) {
            $beforeFullEvaluation = app(ExamResultPublishPolicy::class)->allowsBeforeFullEvaluation($this->school_branch_id);
            $request->attributes->set(ExamResultPublishPolicy::KEY, $beforeFullEvaluation);
        }
        $canPublish = ExamResultPublishPolicy::canPublish(
            ['total' => $totalCandidates, 'not_evaluated' => $notEvaluatedCount],
            $beforeFullEvaluation
        );

        // Published or scheduled once a publication exists (one per exam);
        // otherwise whether every candidate has been evaluated.
        $publication = $this->relationLoaded('examResultPublication')
            ? $this->examResultPublication->first()
            : $this->examResultPublication()->first();
        $publishedAt = $publication?->published_at ? Carbon::parse($publication->published_at) : null;

        if ($publishedAt) {
            $publicationStatus = $publishedAt->lte($now) ? 'published' : 'scheduled';
        } else {
            $publicationStatus = $isReadyToPublish ? 'ready_to_publish' : 'pending_evaluation';
        }

        return [
            'id'                        => $this->id,
            'exam_name'                 => $this->examType->exam_name ?? null,
            'exam_type'                 => $this->examType->type ?? null,
            'semester_name'             => $this->examType->semesters->name ?? null,
            'specialty_name'            => $this->schoolYear->specialty->specialty_name ?? null,
            'level_name'                => $this->schoolYear->specialty->level->name ?? null,
            'level_number'              => $this->schoolYear->specialty->level->level ?? null,
            'start_date'                => $this->start_date,
            'end_date'                  => $this->end_date,
            'status'                    => $status,
            'publication_status'        => $publicationStatus,
            'published_at'              => $publishedAt?->toIso8601String(),
            'is_ready_to_publish'       => $isReadyToPublish,
            // Every candidate evaluated, or the school allows publishing before that.
            'can_publish'               => $canPublish,
            'publishes_before_full_evaluation' => $beforeFullEvaluation,
            'total_candidates'          => $totalCandidates,
            'evaluated_candidates'      => $evaluatedCount,
            'not_evaluated_candidates'  => $notEvaluatedCount,
            'timetable_published'       => $this->timetable_published ? 'created' : 'not created',
            'school_year'               => $this->schoolYear->systemAcademicYear->name ?? null,
            'academic_year_start'       => $this->schoolYear->start_date ?? null,
            'academic_year_end'         => $this->schoolYear->end_date ?? null,
            'max_score'                 => $this->max_score,
            'is_grade_scale_configured' => $this->grades_category_id ? true : false,
            'created_at'                => $this->created_at ?? null,
            'updated_at'                => $this->updated_at ?? null,
        ];
    }
}
