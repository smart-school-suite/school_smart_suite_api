<?php

namespace App\Jobs\Resit;

use App\Services\Resit\ResitExamBuilder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Brings the resit exam an exam leads to up to date after its scores change
 * (creating it when it is now due, removing it when nobody resits any more),
 * following the school's resit timing. See ResitExamBuilder.
 */
class SyncResitExamJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $backoff = 10;

    protected string $examId;
    protected string $schoolBranchId;

    public function __construct(string $examId, string $schoolBranchId)
    {
        $this->examId = $examId;
        $this->schoolBranchId = $schoolBranchId;
    }

    public function handle(ResitExamBuilder $builder): void
    {
        $builder->syncForExam($this->schoolBranchId, $this->examId);
    }
}
