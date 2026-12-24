<?php

namespace App\Jobs\SemesterTimetable;

use App\Models\SchoolSemester;
use App\Models\Student;
use App\Notifications\Student\SemesterTimetablePublished;
use App\Services\Push\PushDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/**
 * Tells a semester's students by push only (no in-app notification, no
 * email) that their class timetable changed: another version was made the
 * active one.
 *
 * Each student's push has its own id, which SendPushNotification uses to
 * send it to each device once, so a retry doesn't push twice.
 */
class PushSemesterTimetableUpdated implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public array $backoff = [10, 60, 180];

    /** One push id per student, fixed when the job is made, so retries reuse it. */
    public string $batchId;

    public function __construct(public string $schoolSemesterId)
    {
        $this->batchId = (string) Str::uuid();
    }

    public function handle(PushDispatcher $dispatcher): void
    {
        $semester = SchoolSemester::with(['semester', 'schoolYear'])->find($this->schoolSemesterId);
        $specialtyId = $semester?->schoolYear?->specialty_id;
        if (!$semester || !$specialtyId) {
            return;
        }

        $notification = new SemesterTimetablePublished((string) $semester->id, (string) ($semester->semester?->name ?? 'semester'), updated: true);
        $data = [
            'type' => $notification->type(),
            'title' => $notification->title(),
            'body' => $notification->body(),
            'route' => $notification->route(),
            ...$notification->ids(),
        ];

        Student::where('specialty_id', $specialtyId)
            ->where('school_branch_id', $semester->school_branch_id)
            ->where('dropout_status', false)
            ->chunkById(500, function ($students) use ($dispatcher, $data) {
                foreach ($students as $student) {
                    $dispatcher->dispatch(
                        $student,
                        Uuid::uuid5($this->batchId, (string) $student->id)->toString(),
                        $data,
                        SemesterTimetablePublished::class,
                        explicit: true,
                    );
                }
            });
    }
}
