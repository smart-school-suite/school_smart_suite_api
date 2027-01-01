<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;

/**
 * Gives existing students the enrolment their `students` row describes, and
 * reports those needing attention. It never changes or repeats an enrolment
 * that exists, so it is safe on every deploy:
 *
 *   php artisan db:seed --class=StudentEnrollmentSeeder
 *
 * The same as `php artisan students:enrollments`; the migration that creates
 * student_enrollments already runs it once.
 */
class StudentEnrollmentSeeder extends Seeder
{
    public function run(): void
    {
        Artisan::call('students:enrollments', [], $this->command?->getOutput());
    }
}
