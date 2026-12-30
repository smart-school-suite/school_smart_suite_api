<?php

namespace App\Console\Commands\CourseMaterial;

use App\Services\CourseMaterial\MaterialCleanup;
use Illuminate\Console\Command;

class CleanCourseMaterialsCommand extends Command
{
    protected $signature = 'course-materials:clean';

    protected $description = 'Delete the files of course material uploads that were never finished and of deleted materials';

    public function handle(MaterialCleanup $cleanup): int
    {
        $cleaned = $cleanup->run();
        $this->info("Cleaned {$cleaned['uploads']} upload(s) and {$cleaned['files']} deleted file(s).");

        return self::SUCCESS;
    }
}
