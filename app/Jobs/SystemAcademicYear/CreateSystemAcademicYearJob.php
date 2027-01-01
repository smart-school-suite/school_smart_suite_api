<?php

namespace App\Jobs\SystemAcademicYear;

use App\Models\AcademicYear\SystemAcademicYear;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Foundation\Bus\Dispatchable;

class CreateSystemAcademicYearJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;
    public $timeout = 120;

    /** Adds the running academic year and the next one; the same rule as the seeder. */
    public function handle(): void
    {
        SystemAcademicYear::ensureCurrentAndNext();
    }
}
