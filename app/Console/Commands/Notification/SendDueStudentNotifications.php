<?php

namespace App\Console\Commands\Notification;

use App\Services\Notification\DueStudentNotifications;
use Illuminate\Console\Command;

/**
 * Tells students about results, announcements and events whose publication
 * time has come (see DueStudentNotifications).
 */
class SendDueStudentNotifications extends Command
{
    protected $signature = 'notifications:send-due';

    protected $description = 'Notify students of results, announcements and events that are now published';

    public function handle(DueStudentNotifications $due): int
    {
        foreach ($due->run() as $kind => $count) {
            if ($count > 0) {
                $this->info("{$kind}: {$count}");
            }
        }
        return self::SUCCESS;
    }
}
