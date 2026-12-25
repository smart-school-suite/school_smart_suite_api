<?php

namespace App\Services\ResitTimetable;

use App\Exceptions\ResitTimetable\ResitJointCoursesWithoutTime;
use App\Jobs\ResitTimetable\GenerateResitTimetable;
use App\Models\Job\SystemJob;
use App\Models\ResitExam;
use App\Models\ResitTimetable\ResitTimetableVersion;
use App\Services\ResitTimetable\Support\JointResitCourses;

class ResitTimetableGenerationDispatcher
{
    public function __construct(private JointResitCourses $jointCourses) {}

    public function dispatch(object $currentSchool, array $payload, object $user): ResitTimetableVersion
    {
        // Checked before a version is created, so a refused request leaves nothing behind.
        $this->jointCourses->sync($currentSchool->id, $payload['resit_exam_id']);
        $unscheduled = $this->jointCourses->withoutTime($currentSchool->id, $payload['resit_exam_id']);
        if ($unscheduled) {
            throw new ResitJointCoursesWithoutTime($unscheduled);
        }

        $version = !empty($payload['version_id'])
            ? ResitTimetableVersion::where('school_branch_id', $currentSchool->id)
                ->where('resit_exam_id', $payload['resit_exam_id'])
                ->find($payload['version_id'])
            : null;
        $version ??= ResitTimetableVersion::createNext($currentSchool->id, $payload['resit_exam_id']);
        // The workspace's settings become the version's, and the ones its timetable was generated with.
        $settings = $payload['settings'] ?? null;
        unset($payload['settings']);
        $version->update([
            'scheduler_status' => ResitTimetableVersion::STATUS_GENERATING,
            ...($settings !== null ? ['settings' => $settings, 'generated_settings' => $settings] : []),
        ]);
        $payload['version_id'] = $version->id;

        $systemJob = SystemJob::create([
            'type' => 'Resit Timetable Generation',
            'context_type' => ResitExam::class,
            'stage' => 'Processing',
            'context_id' => $payload['resit_exam_id'],
            'initiated_by_id' => $user->id,
            'initiated_by_type' => $user::class,
            'queue' => 'database',
            'started_at' => now(),
            'payload' => $payload,
        ]);

        GenerateResitTimetable::dispatch($currentSchool, $payload, $systemJob->id);

        return $version;
    }
}
