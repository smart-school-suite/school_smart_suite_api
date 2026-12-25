<?php

namespace App\Services\ResitExam;

use App\Models\Exam\Exam;
use App\Models\Promotion\PromotionRun;
use App\Models\ResitCandidates;
use App\Models\ResitExam;
use App\Models\ResitExamRef;
use App\Models\Resitexamtimetable;
use App\Models\ResitMarks;
use App\Models\ResitResultPublication;
use App\Models\ResitResults;
use App\Services\Helpers\DateRules\DateRangeRules;

/**
 * What may change on a resit exam, and within which limits, as ExamUpdatePolicy
 * does for exams. The update endpoint enforces it and the update drawer shows it.
 *
 * - A resit exam whose results are published, whose academic year has ended or
 *   is promoting its students, is read-only.
 * - Its exam type and academic year never change: they come from the exams it
 *   holds the resits of.
 * - Its start date changes only before it starts; its end date until it ends.
 *   Dates never move into the past, start after the exams it resits have
 *   ended, stay within the academic year and keep every timetabled paper
 *   inside them.
 * - Its max score changes only before any resit score is recorded.
 */
class ResitExamUpdatePolicy
{
    use DateRangeRules;

    private const PROMOTION_STARTED = ['evaluating', 'processing', 'completed', 'completed_with_issues', 'scheduled'];

    /** The rules for the resit exam as it is now, for the update drawer. */
    public function describe(ResitExam $exam): array
    {
        $exam->loadMissing(['examType', 'schoolYear.systemAcademicYear', 'schoolYear.specialty.level']);
        $year = $exam->schoolYear;
        $context = $this->context($exam);
        $status = $this->status($exam);
        $readOnly = $this->readOnlyReasons($exam, $context);

        $startReasons = $readOnly ?: ($status !== 'upcoming'
            ? ["The resit exam began on {$this->human($exam->start_date)}. A start date that has passed cannot change."]
            : []);
        $endReasons = $readOnly ?: ($status === 'ended'
            ? ["The resit exam ended on {$this->human($exam->end_date)}. Its dates are history and cannot change."]
            : []);
        $scoreReasons = $readOnly ?: $this->maxScoreReasons($context);

        return [
            'id' => $exam->id,
            'status' => $status,
            'read_only' => !empty($readOnly),
            'exam_type' => [
                'id' => $exam->examType?->id,
                'name' => $exam->examType?->exam_name,
                'type' => $exam->examType?->type,
                'semester' => $exam->examType?->semester,
            ],
            'academic_year' => [
                'id' => $year?->id,
                'name' => $year?->systemAcademicYear?->name,
                'start_date' => $this->date($year?->start_date),
                'end_date' => $this->date($year?->end_date),
                'specialty' => $year?->specialty?->specialty_name,
                'level' => $year?->specialty?->level?->name,
            ],
            // Where the resit's dates must fall.
            'window' => $context['window'],
            // The exams it holds the resits of.
            'resit_of' => $context['resit_of'],
            'start_date' => $this->date($exam->start_date),
            'end_date' => $this->date($exam->end_date),
            'max_score' => (float) $exam->max_score,
            'fields' => [
                'start_date' => [
                    'editable' => empty($startReasons),
                    'reasons' => $startReasons,
                    ...$this->startBounds($context, $this->date($exam->end_date)),
                ],
                'end_date' => [
                    'editable' => empty($endReasons),
                    'reasons' => $endReasons,
                    ...$this->endBounds($context, $this->date($exam->start_date)),
                ],
                'max_score' => [
                    'editable' => empty($scoreReasons),
                    'reasons' => $scoreReasons,
                    'min' => 0,
                    'max' => 999.99,
                ],
                'exam_type_id' => [
                    'editable' => false,
                    'reasons' => ['It is the resit of the exams it was created for, so its exam type never changes.'],
                ],
                'school_year_id' => [
                    'editable' => false,
                    'reasons' => ["Its candidates and courses come from this academic year's exams, so it never changes."],
                ],
            ],
            'dependents' => $context['counts'],
        ];
    }

    /** Checks the requested changes against the rules and returns the ones that actually change. */
    public function validatedChanges(ResitExam $exam, array $data): array
    {
        $context = $this->context($exam);
        $status = $this->status($exam);

        $changes = collect([
            'start_date' => isset($data['start_date']) ? substr((string) $data['start_date'], 0, 10) : null,
            'end_date' => isset($data['end_date']) ? substr((string) $data['end_date'], 0, 10) : null,
            'max_score' => isset($data['max_score']) && $data['max_score'] !== '' ? (float) $data['max_score'] : null,
        ])
            ->filter(fn($value) => $value !== null && $value !== '')
            ->reject(fn($value, $field) => $field === 'max_score'
                ? abs($value - (float) $exam->max_score) < 0.0001
                : $value === $this->date($exam->{$field}))
            ->all();

        if (empty($changes)) {
            $this->fail('No Changes', 'Change at least one field before saving.');
        }
        if ($readOnly = $this->readOnlyReasons($exam, $context)) {
            $this->fail('Resit Exam Is Read-Only', $readOnly[0], 409);
        }
        if (isset($changes['max_score']) && ($reasons = $this->maxScoreReasons($context))) {
            $this->fail('Max Score Cannot Change', $reasons[0], 409);
        }
        if (isset($changes['start_date']) && $status !== 'upcoming') {
            $this->fail('Start Date Cannot Change', "The resit exam began on {$this->human($exam->start_date)}. A start date that has passed cannot change.", 409);
        }
        if (isset($changes['end_date']) && $status === 'ended') {
            $this->fail('End Date Cannot Change', "The resit exam ended on {$this->human($exam->end_date)}. Its dates are history and cannot change.", 409);
        }

        $start = $changes['start_date'] ?? $this->date($exam->start_date);
        $end = $changes['end_date'] ?? $this->date($exam->end_date);
        if ($start > $end) {
            $this->fail('Invalid Date Range', 'The start date must be on or before the end date.');
        }
        if (isset($changes['start_date'])) {
            $this->assertWithin('start date', $start, $this->startBounds($context, $end));
        }
        if (isset($changes['end_date'])) {
            $this->assertWithin('end date', $end, $this->endBounds($context, $start));
        }

        return $changes;
    }

    private function readOnlyReasons(ResitExam $exam, array $context): array
    {
        $reasons = [];
        if ($context['published']) {
            $reasons[] = 'Its results have been published to students, so the resit exam can no longer change.';
        }
        $yearEnd = $this->date($exam->schoolYear?->end_date);
        if ($yearEnd && $yearEnd < $this->today()) {
            $reasons[] = "Its academic year ended on {$this->human($yearEnd)}, so the resit exam can no longer change.";
        }
        if ($context['promotion_started']) {
            $reasons[] = 'Students are being or have been promoted out of its academic year, so the resit exam can no longer change.';
        }
        return $reasons;
    }

    private function maxScoreReasons(array $context): array
    {
        return $context['evaluated']
            ? ['Resit scores have already been recorded, so the max score can no longer change.']
            : [];
    }

    private function startBounds(array $context, string $end): array
    {
        $min = [['date' => $this->today(), 'why' => 'it cannot be in the past']];
        $max = [['date' => $end, 'why' => 'it must be on or before the end date', 'kind' => 'pair']];

        if ($context['after']) {
            $min[] = ['date' => $context['after']['date'], 'why' => $context['after']['why'], 'kind' => 'window'];
        }
        if ($context['window']['end_date']) {
            $max[] = ['date' => $context['window']['end_date'], 'why' => 'the academic year ends on ' . $this->human($context['window']['end_date']), 'kind' => 'window'];
        }
        if ($context['first_slot']) {
            $max[] = ['date' => $context['first_slot'], 'why' => 'the timetable has a paper on ' . $this->human($context['first_slot'])];
        }

        return $this->bounds($min, $max);
    }

    private function endBounds(array $context, string $start): array
    {
        $min = [
            ['date' => $start, 'why' => 'it must be on or after the start date', 'kind' => 'pair'],
            ['date' => $this->today(), 'why' => 'it cannot be in the past'],
        ];
        $max = [];

        if ($context['window']['end_date']) {
            $max[] = ['date' => $context['window']['end_date'], 'why' => 'the academic year ends on ' . $this->human($context['window']['end_date']), 'kind' => 'window'];
        }
        if ($context['last_slot']) {
            $min[] = ['date' => $context['last_slot'], 'why' => 'the timetable has a paper on ' . $this->human($context['last_slot'])];
        }

        return $this->bounds($min, $max);
    }

    /** What the resit exam depends on and what depends on it. */
    private function context(ResitExam $exam): array
    {
        $exam->loadMissing(['schoolYear']);
        $examIds = ResitExamRef::where('resit_exam_id', $exam->id)->pluck('exam_id');
        $exams = Exam::whereIn('id', $examIds)->with('examType')->get();
        $lastExam = $exams->sortByDesc(fn($item) => $this->date($item->end_date))->first();
        $slots = Resitexamtimetable::where('resit_exam_id', $exam->id);
        $year = $exam->schoolYear;

        return [
            'window' => [
                'label' => 'the academic year',
                'source' => 'academic_year',
                'start_date' => $this->date($year?->start_date),
                'end_date' => $this->date($year?->end_date),
            ],
            // A resit starts once the exams it resits have ended.
            'after' => $lastExam?->end_date ? [
                'date' => $this->shift($this->date($lastExam->end_date), 1),
                'why' => ($lastExam->examType?->exam_name ?? 'the exam it resits') . ' ends on ' . $this->human($lastExam->end_date),
            ] : null,
            'resit_of' => $exams->map(fn($item) => [
                'id' => $item->id,
                'name' => $item->examType?->exam_name,
                'start_date' => $this->date($item->start_date),
                'end_date' => $this->date($item->end_date),
            ])->values()->all(),
            'evaluated' => ResitMarks::where('resit_exam_id', $exam->id)->exists()
                || ResitResults::where('resit_exam_id', $exam->id)->exists(),
            'first_slot' => $this->date((clone $slots)->min('date')),
            'last_slot' => $this->date((clone $slots)->max('date')),
            'published' => ResitResultPublication::where('resit_exam_id', $exam->id)->exists(),
            'promotion_started' => $exam->school_year_id
                && PromotionRun::where('school_year_id', $exam->school_year_id)->whereIn('status', self::PROMOTION_STARTED)->exists(),
            'counts' => [
                'candidates' => ResitCandidates::where('resit_exam_id', $exam->id)->count(),
                'scores' => ResitMarks::where('resit_exam_id', $exam->id)->count(),
                'timetable_slots' => (clone $slots)->count(),
                'grade_scale' => (bool) $exam->grades_category_id,
            ],
        ];
    }

    private function status(ResitExam $exam): string
    {
        $today = $this->today();
        return match (true) {
            $this->date($exam->end_date) < $today => 'ended',
            $this->date($exam->start_date) <= $today => 'ongoing',
            default => 'upcoming',
        };
    }
}
