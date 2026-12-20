<?php

namespace App\Jobs\Resit;

use App\Services\Resit\ResitExamBuilder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Creates (or brings up to date) the resit exam a fully evaluated exam leads to:
 * the semester's resit, or the End of Year Resit, following the school's
 * resit timing. See ResitExamBuilder.
 */
class CreateResitExamJob implements ShouldQueue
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
