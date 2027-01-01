<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\AcademicYear\SystemAcademicYear;

class SystemAcademicYearSeeder extends Seeder
{
    /**
     * Adds the running academic year and the next one if they are missing.
     * It runs on every deploy, so it never deletes: removing a past year
     * would fail on its foreign keys (stopping the deploy) or cascade into
     * the schools' academic years and everything recorded in them.
     */
    public function run(): void
    {
        SystemAcademicYear::ensureCurrentAndNext();
    }
}
