<?php

namespace App\Services\ExamJointCourse;

use App\Models\Exam\Exam;
use App\Models\ExamJointCourse\ExamJointCourse;
use App\Models\ExamJointCourse\ExamJointCourseSlot;
use App\Services\Exam\ExamUpdatePolicy;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * When the exam periods of a joint exam's specialties share no day, works out
 * whether moving some of them makes them overlap, within the rules every exam
 * update follows (ExamUpdatePolicy): a period only moves while the exam is
 * upcoming and editable, never into the past, stays inside its semester (or
 * academic year), and keeps its timetabled papers and its other joint exams'
 * times inside it. A moved period keeps its length.
 *
 * The plan leaves the most exams where they are, then shares the most days,
 * then moves the dates the least.
 */
class JointExamDateFix
{
    public function __construct(private ExamUpdatePolicy $policy) {}

    /**
     * @param Collection<int, \App\Models\Exams> $linked the joint exam's linked exams
     * @return array{periods: array, fix: ?array, blocked: array, shared: ?array}
     */
    public function plan(ExamJointCourse $jointCourse, Collection $linked, callable $label): array
    {
        $today = now()->toDateString();
        $periods = $linked->map(fn($linkedExam) => $this->period($jointCourse, $linkedExam, $label))->values();

        $undated = $periods->filter(fn(array $period) => !$period['start_date'] || !$period['end_date']);
        if ($undated->isNotEmpty()) {
            return [
                'periods' => $periods->all(),
                'shared' => null,
                'fix' => null,
                'blocked' => $undated->map(fn(array $period) => "{$this->name($period)} has no exam dates yet. Set them in Exams first.")->values()->all(),
            ];
        }

        $shared = $this->intersect($periods, $today);
        if ($shared) {
            return ['periods' => $periods->all(), 'shared' => $shared, 'fix' => null, 'blocked' => []];
        }

        $best = null;
        foreach ($periods as $anchor) {
            $plan = $this->planAround($anchor, $periods, $today);
            if ($plan && (!$best || $this->better($plan, $best))) {
                $best = $plan;
            }
        }

        if (!$best) {
            return [
                'periods' => $periods->all(),
                'shared' => null,
                'fix' => null,
                'blocked' => $this->blockedReasons($periods, $today),
            ];
        }

        $changes = collect($best['changes'])->values()->all();

        return [
            'periods' => $periods->all(),
            'shared' => null,
            'fix' => [
                'changes' => $changes,
                'shared' => $best['shared'],
                'token' => $this->token($changes),
            ],
            'blocked' => [],
        ];
    }

    /** A stable fingerprint of a plan, so a fix is applied only as it was shown. */
    public function token(array $changes): string
    {
        return sha1(json_encode(collect($changes)->map(fn(array $change) => [$change['exam_id'], $change['to']['start_date'], $change['to']['end_date']])->sortBy(0)->values()->all()));
    }

    /** An exam's period and how far it may move. */
    private function period(ExamJointCourse $jointCourse, $linkedExam, callable $label): array
    {
        $exam = Exam::with(['examType', 'schoolYear'])->find($linkedExam->id);
        $rules = $this->policy->describe($exam);
        $start = $rules['start_date'];
        $end = $rules['end_date'];

        $startField = $rules['fields']['start_date'];
        $endField = $rules['fields']['end_date'];
        $reasons = array_values(array_unique([...$startField['reasons'], ...$endField['reasons']]));

        // The tightest limits on each side, without the start-before-end pair (both dates move together).
        $outer = fn(array $limits, string $side) => collect($limits[$side])->reject(fn(array $limit) => $limit['kind'] === 'pair');

        // Its other joint exams' times must stay inside its period.
        $slotDates = ExamJointCourseSlot::whereHas('examJointCourse.examJcRef', fn($query) => $query->where('exam_id', $exam->id))
            ->where('exam_jc_id', '!=', $jointCourse->id)
            ->pluck('date')
            ->map(fn($date) => substr((string) $date, 0, 10))
            ->sort()
            ->values();

        // Start-side limits (not in the past, inside the window) and end-side ones (timetabled papers) differ:
        // the earliest the period may start, the latest it may end, and the days it must keep.
        $startMin = $outer($startField['limits'], 'min')->sortByDesc('date')->first();
        $endMax = $outer($endField['limits'], 'max')->sortBy('date')->first();
        $mustStartBy = collect([
            ...$outer($startField['limits'], 'max')->all(),
            ...($slotDates->isNotEmpty() ? [['date' => $slotDates->first(), 'reason' => 'another joint exam is on ' . $this->human($slotDates->first())]] : []),
        ])->sortBy('date')->first();
        $mustEndFrom = collect([
            ...$outer($endField['limits'], 'min')->all(),
            ...($slotDates->isNotEmpty() ? [['date' => $slotDates->last(), 'reason' => 'another joint exam is on ' . $this->human($slotDates->last())]] : []),
        ])->sortByDesc('date')->first();

        return [
            'exam_id' => $exam->id,
            'specialty' => $label($linkedExam),
            'exam_name' => $exam->examType?->exam_name,
            'start_date' => $start,
            'end_date' => $end,
            'movable' => $startField['editable'] && $endField['editable'],
            'reasons' => $reasons,
            'earliest_start' => $startMin['date'] ?? null,
            'earliest_start_reason' => $startMin['reason'] ?? null,
            'latest_end' => $endMax['date'] ?? null,
            'latest_end_reason' => $endMax['reason'] ?? null,
            'start_by' => $mustStartBy['date'] ?? null,
            'start_by_reason' => $mustStartBy['reason'] ?? null,
            'end_from' => $mustEndFrom['date'] ?? null,
            'end_from_reason' => $mustEndFrom['reason'] ?? null,
            'window' => $rules['window'],
        ];
    }

    /** Leaves the anchor where it is and moves the others onto it, if they can. */
    private function planAround(array $anchor, Collection $periods, string $today): ?array
    {
        $shared = ['start_date' => max($anchor['start_date'], $today), 'end_date' => $anchor['end_date']];
        if ($shared['start_date'] > $shared['end_date']) {
            return null;
        }

        $changes = [];
        $others = $periods->reject(fn(array $period) => $period['exam_id'] === $anchor['exam_id']);

        // Those that stay first, so the ones that move are placed on what is left.
        foreach ($others->sortBy(fn(array $period) => $this->overlaps($period, $shared) ? 0 : 1) as $period) {
            if ($this->overlaps($period, $shared)) {
                $shared = $this->clip($shared, $period);
                continue;
            }
            if (!$period['movable']) {
                return null;
            }
            $moved = $this->place($period, $shared);
            if (!$moved) {
                return null;
            }
            $shared = $this->clip($shared, $moved);
            $changes[] = [
                'exam_id' => $period['exam_id'],
                'specialty' => $period['specialty'],
                'exam_name' => $period['exam_name'],
                'from' => ['start_date' => $period['start_date'], 'end_date' => $period['end_date']],
                'to' => $moved,
                'shift_days' => $this->days($period['start_date'], $moved['start_date']),
            ];
        }

        if ($shared['start_date'] > $shared['end_date']) {
            return null;
        }

        return ['changes' => $changes, 'shared' => $shared];
    }

    /** The same-length period closest to its dates that covers the most of the target, or null. */
    private function place(array $period, array $target): ?array
    {
        $length = $this->days($period['start_date'], $period['end_date']);

        // Where its start may go: after the earliest start, early enough to keep what it must keep, ending in time.
        $low = $period['earliest_start'];
        $high = $period['start_by'];
        if ($period['end_from']) {
            $low = max($low ?? $period['end_from'], $this->shift($period['end_from'], -$length));
        }
        if ($period['latest_end']) {
            $high = min($high ?? $period['latest_end'], $this->shift($period['latest_end'], -$length));
        }
        // Covering the target only needs starts from (target end - length) to the target end.
        $low = max($low ?? $this->shift($target['start_date'], -$length), $this->shift($target['start_date'], -$length));
        $high = min($high ?? $target['end_date'], $target['end_date']);

        $best = null;
        for ($start = $low; $start <= $high; $start = $this->shift($start, 1)) {
            $candidate = ['start_date' => $start, 'end_date' => $this->shift($start, $length)];
            $overlap = $this->clip($target, $candidate);
            $days = $overlap['start_date'] <= $overlap['end_date'] ? $this->days($overlap['start_date'], $overlap['end_date']) + 1 : 0;
            $distance = abs($this->days($period['start_date'], $start));
            if ($days > 0 && (!$best || $days > $best[0] || ($days === $best[0] && $distance < $best[1]))) {
                $best = [$days, $distance, $candidate];
            }
        }

        return $best[2] ?? null;
    }

    private function better(array $plan, array $than): bool
    {
        $moves = count($plan['changes']) <=> count($than['changes']);
        if ($moves !== 0) {
            return $moves < 0;
        }
        $length = fn(array $item) => $this->days($item['shared']['start_date'], $item['shared']['end_date']);
        if ($length($plan) !== $length($than)) {
            return $length($plan) > $length($than);
        }
        $shift = fn(array $item) => collect($item['changes'])->sum(fn(array $change) => abs($change['shift_days']));
        return $shift($plan) < $shift($than);
    }

    /** Why no exam can be moved onto the others. */
    private function blockedReasons(Collection $periods, string $today): array
    {
        $reasons = $periods->reject(fn(array $period) => $period['movable'])
            ->map(fn(array $period) => "{$this->name($period)}'s {$period['exam_name']} can't move: " . lcfirst(rtrim($period['reasons'][0] ?? 'its dates are locked', '.')) . '.')
            ->values();

        foreach ($periods->filter(fn(array $period) => $period['movable']) as $period) {
            $limits = array_filter([
                $period['earliest_start'] ? 'start on or after ' . $this->human($period['earliest_start']) . " ({$period['earliest_start_reason']})" : null,
                $period['latest_end'] ? 'end by ' . $this->human($period['latest_end']) . " ({$period['latest_end_reason']})" : null,
            ]);
            if ($limits) {
                $reasons->push("{$this->name($period)}'s {$period['exam_name']} must " . implode(' and ', $limits) . ', so it can\'t reach the others.');
            }
        }

        return $reasons->isNotEmpty() ? $reasons->all() : ['No dates fit every exam period within their semesters.'];
    }

    private function intersect(Collection $periods, string $today): ?array
    {
        $shared = [
            'start_date' => max($periods->max('start_date'), $today),
            'end_date' => $periods->min('end_date'),
        ];
        return $shared['start_date'] <= $shared['end_date'] ? $shared : null;
    }

    private function overlaps(array $period, array $range): bool
    {
        return $period['start_date'] <= $range['end_date'] && $period['end_date'] >= $range['start_date'];
    }

    private function clip(array $range, array $period): array
    {
        return ['start_date' => max($range['start_date'], $period['start_date']), 'end_date' => min($range['end_date'], $period['end_date'])];
    }

    private function days(string $from, string $to): int
    {
        return (int) Carbon::parse($from)->diffInDays(Carbon::parse($to), false);
    }

    private function shift(string $date, int $days): string
    {
        return Carbon::parse($date)->addDays($days)->toDateString();
    }

    /** "Networking · Level One" → "Networking". */
    private function name(array $period): string
    {
        return explode(' · ', $period['specialty'])[0];
    }

    private function human(string $date): string
    {
        return Carbon::parse($date)->format('j M Y');
    }
}
