<?php

namespace App\Schedular\SemesterTimetable\Grid;

/**
 * Lays out the teaching periods of one school day around its breaks.
 *
 * Breaks are fixed clock intervals: they are clipped to the school day,
 * overlapping or touching breaks are merged, and they are cut out of the
 * day. Each free stretch that remains is filled from its start with as many
 * full-length periods as fit; the next period starts as soon as a break
 * ends. Periods never overlap a break, are never shortened, and a break is
 * never moved. Time too short for another full period is left free (idle).
 *
 * This is the most full periods a day can hold without moving a break or
 * changing the period length. Every part of the engine that needs the day's
 * periods uses this class, so they all agree.
 *
 * All times are minutes from midnight.
 */
class DayPeriodGenerator
{
    /**
     * @param array<int, array{start: int, end: int, name?: string}> $breaks
     * @return array{
     *   periods: array<int, array{start: int, end: int}>,
     *   breaks: array<int, array{start: int, end: int, name: string}>,
     *   idle: array<int, array{start: int, end: int}>,
     * }
     */
    public function generate(int $open, int $close, int $duration, array $breaks): array
    {
        $breaks = $this->normalizeBreaks($open, $close, $breaks);
        $periods = [];
        $idle = [];

        if ($duration <= 0 || $close <= $open) {
            return ['periods' => [], 'breaks' => $breaks, 'idle' => []];
        }

        foreach ($this->freeStretches($open, $close, $breaks) as [$start, $end]) {
            $cursor = $start;
            while ($cursor + $duration <= $end) {
                $periods[] = ['start' => $cursor, 'end' => $cursor + $duration];
                $cursor += $duration;
            }
            if ($cursor < $end) {
                $idle[] = ['start' => $cursor, 'end' => $end];
            }
        }

        return ['periods' => $periods, 'breaks' => $breaks, 'idle' => $idle];
    }

    /**
     * Breaks clipped to the school day, sorted, with overlapping or touching
     * breaks merged (their names joined).
     *
     * @return array<int, array{start: int, end: int, name: string}>
     */
    public function normalizeBreaks(int $open, int $close, array $breaks): array
    {
        $clipped = [];
        foreach ($breaks as $break) {
            $start = max($open, (int) $break['start']);
            $end = min($close, (int) $break['end']);
            if ($end > $start) {
                $clipped[] = ['start' => $start, 'end' => $end, 'name' => $break['name'] ?? 'Break'];
            }
        }

        usort($clipped, fn(array $a, array $b) => [$a['start'], $a['end']] <=> [$b['start'], $b['end']]);

        $merged = [];
        foreach ($clipped as $break) {
            $last = count($merged) - 1;
            if ($last >= 0 && $break['start'] <= $merged[$last]['end']) {
                $merged[$last]['end'] = max($merged[$last]['end'], $break['end']);
                if (!str_contains($merged[$last]['name'], $break['name'])) {
                    $merged[$last]['name'] .= ' & ' . $break['name'];
                }
                continue;
            }
            $merged[] = $break;
        }

        return $merged;
    }

    /** @return array<int, array{0: int, 1: int}> the parts of the day outside breaks */
    public function freeStretches(int $open, int $close, array $normalizedBreaks): array
    {
        $stretches = [];
        $cursor = $open;

        foreach ($normalizedBreaks as $break) {
            if ($break['start'] > $cursor) {
                $stretches[] = [$cursor, $break['start']];
            }
            $cursor = max($cursor, $break['end']);
        }

        if ($cursor < $close) {
            $stretches[] = [$cursor, $close];
        }

        return $stretches;
    }
}
