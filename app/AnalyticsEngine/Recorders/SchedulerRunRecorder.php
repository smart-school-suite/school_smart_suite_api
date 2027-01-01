<?php

namespace App\AnalyticsEngine\Recorders;

use App\AnalyticsEngine\AnalyticsManager;
use App\AnalyticsEngine\Enums\EventCategory;
use Illuminate\Support\Str;
use Throwable;

/**
 * Records a timetable generation by the engines inside this application
 * (app/Schedular), as the same scheduler.* events an external scheduler sends
 * to the ingestion endpoint. Sizes and scores only: no names, no timetable.
 */
class SchedulerRunRecorder
{
    public function __construct(private readonly AnalyticsManager $analytics) {}

    /**
     * Runs the engine and returns its response unchanged.
     *
     * @template T of object
     * @param string $engine semester, exam or resit
     * @param array $input the body given to the engine
     * @param callable(): T $run
     * @return T
     */
    public function record(string $engine, string $branchId, array $input, callable $run): object
    {
        if (! $this->analytics->enabled()) {
            return $run();
        }

        $size = [
            'engine' => $engine,
            'run_id' => (string) Str::uuid(),
            'courses' => count(array_unique(array_column($input['courses'] ?? $input['teacher_courses'] ?? [], 'course_id'))),
            'teachers' => count($input['teachers'] ?? $input['invigilators'] ?? []),
            'rooms' => count($input['halls'] ?? []),
        ];
        $this->event('scheduler.requested', $branchId, $size);

        $started = hrtime(true);
        try {
            $response = $run();
        } catch (Throwable $e) {
            $this->event('scheduler.failed', $branchId, $size + ['duration_ms' => $this->since($started), 'exception' => $e::class]);

            throw $e;
        }
        $duration = $this->since($started);

        $this->event(match (strtolower((string) ($response->status ?? ''))) {
            'optimal' => 'scheduler.completed',
            'partial' => 'scheduler.partial',
            default => 'scheduler.infeasible',
        }, $branchId, $size + $this->outcome($response) + ['duration_ms' => $duration]);

        return $response;
    }

    private function outcome(object $response): array
    {
        try {
            return [
                'slots' => array_sum(array_map(
                    static fn ($day) => count(array_filter($day['slots'] ?? [], static fn ($slot) => ! empty($slot['course_id']))),
                    $response->timetable ?? [],
                )),
                'unplaced' => isset($response->unplaced_courses) ? count($response->unplaced_courses) : null,
                'hard_violations' => count($response->diagnostics['hard'] ?? []),
                'soft_violations' => count($response->diagnostics['soft'] ?? []),
            ];
        } catch (Throwable) {
            return []; // The run matters, not its statistics.
        }
    }

    private function event(string $name, string $branchId, array $properties): void
    {
        $this->analytics->record($name, $properties, ['schoolBranchId' => $branchId, 'tenantId' => null], EventCategory::Scheduler);
    }

    private function since(int $started): float
    {
        return round((hrtime(true) - $started) / 1e6, 3);
    }
}
