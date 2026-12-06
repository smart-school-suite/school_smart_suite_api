<?php

namespace App\Schedular\SemesterTimetable\Grid;

/**
 * The breaks of each school day, read from the hard constraints.
 *
 *  break_period:      the main break {start_time, end_time,
 *                     day_exceptions: [{day, start_time, end_time}],
 *                     no_break_exceptions: [day] | bool}
 *  additional_breaks: more breaks the same day (morning break, lunch...)
 *                     [{name?, start_time, end_time, days?: [day]}]
 *                     without `days` a break applies to every school day.
 *
 * A day listed in no_break_exceptions has no break at all. Breaks are fixed
 * clock intervals: periods are generated around them (DayPeriodGenerator),
 * they never move.
 */
class BreakSchedule
{
    private function __construct(
        private readonly ?array $main,
        private readonly array $mainExceptions,
        private readonly bool|array $noBreakDays,
        private readonly array $additional,
    ) {}

    public static function fromHardConstraints(array $hardConstraints): self
    {
        $bp = $hardConstraints['break_period'] ?? [];

        $main = !empty($bp['start_time']) && !empty($bp['end_time'])
            ? ['start_time' => $bp['start_time'], 'end_time' => $bp['end_time'], 'name' => $bp['name'] ?? 'Break']
            : null;

        $exceptions = [];
        foreach ($bp['day_exceptions'] ?? [] as $exception) {
            if (!empty($exception['day']) && !empty($exception['start_time']) && !empty($exception['end_time'])) {
                $exceptions[strtolower($exception['day'])] = [
                    'start_time' => $exception['start_time'],
                    'end_time' => $exception['end_time'],
                    'name' => $main['name'] ?? 'Break',
                ];
            }
        }

        $noBreak = $bp['no_break_exceptions'] ?? false;
        if (is_array($noBreak)) {
            $noBreak = array_map('strtolower', $noBreak);
        }

        $additional = [];
        foreach ($hardConstraints['additional_breaks'] ?? [] as $index => $break) {
            if (empty($break['start_time']) || empty($break['end_time'])) {
                continue;
            }
            $additional[] = [
                'name' => $break['name'] ?? 'Break ' . ($index + 2),
                'start_time' => $break['start_time'],
                'end_time' => $break['end_time'],
                'days' => isset($break['days']) && is_array($break['days']) && $break['days'] !== []
                    ? array_map('strtolower', $break['days'])
                    : null,
            ];
        }

        return new self($main, $exceptions, $noBreak, $additional);
    }

    public function hasNoBreak(string $day): bool
    {
        $day = strtolower($day);
        return is_bool($this->noBreakDays) ? $this->noBreakDays : in_array($day, $this->noBreakDays, true);
    }

    /**
     * The main break of a day (with its day exception), or null.
     *
     * @return ?array{start_time: string, end_time: string, name: string}
     */
    public function mainFor(string $day): ?array
    {
        $day = strtolower($day);
        if ($this->hasNoBreak($day)) {
            return null;
        }
        return $this->mainExceptions[$day] ?? $this->main;
    }

    /**
     * Every break of a day as configured, sorted by start time (not clipped or merged).
     *
     * @return array<int, array{start_time: string, end_time: string, name: string}>
     */
    public function windowsFor(string $day): array
    {
        $day = strtolower($day);
        if ($this->hasNoBreak($day)) {
            return [];
        }

        $windows = array_filter([$this->mainFor($day)]);
        foreach ($this->additional as $break) {
            if ($break['days'] === null || in_array($day, $break['days'], true)) {
                $windows[] = ['start_time' => $break['start_time'], 'end_time' => $break['end_time'], 'name' => $break['name']];
            }
        }

        usort($windows, fn(array $a, array $b) => strcmp($a['start_time'], $b['start_time']));

        return array_values($windows);
    }

    /** @return array<int, array{start: int, end: int, name: string}> breaks of a day in minutes */
    public function minutesFor(string $day): array
    {
        return array_map(fn(array $window) => [
            'start' => self::toMinutes($window['start_time']),
            'end' => self::toMinutes($window['end_time']),
            'name' => $window['name'],
        ], $this->windowsFor($day));
    }

    private static function toMinutes(string $time): int
    {
        [$h, $m] = explode(':', $time);
        return (int) $h * 60 + (int) $m;
    }
}
