<?php

namespace App\Jobs\SemesterTimetable;

use App\AnalyticsEngine\Recorders\SchedulerRunRecorder;
use App\Jobs\SemesterTimetable\Concerns\BroadcastsTimetableGeneration;
use App\Jobs\SemesterTimetable\Concerns\CollectsUserErrors;
use App\Jobs\SemesterTimetable\Concerns\GathersGenerationData;
use App\Jobs\SemesterTimetable\Concerns\TracksVersionStatus;
use App\Interpreter\SemesterTimetable\Core\DiagnosticResponseBuilder;
use App\Interpreter\SemesterTimetable\DTOs\DiagnosticContext;
use App\Exceptions\AppException;
use App\Models\Job\SystemJob;
use App\Models\SchoolSemester;
use App\Services\SemesterTimetable\Support\ActiveCommitments;
use App\Models\Hall;
use App\Models\SemesterTimetable\SemesterTimetableVersion;
use App\Models\Teacher;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use App\Models\SemesterTimetable\SemesterTimetable;
use Illuminate\Support\Str;
use App\Schedular\SemesterTimetable\Engine\SchedularEngine;
use App\Schedular\SemesterTimetable\DTO\TimetableContext;
use Throwable;

class GenerateFixedSemesterTimetable implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, BroadcastsTimetableGeneration, TracksVersionStatus, CollectsUserErrors, GathersGenerationData;
    public int $tries = 3;
    public int $timeout = 120;
    public int $backoff = 30;

    protected const PARTIAL = "partial";
    protected const ERROR = "error";
    protected const OPTIMAL = "optimal";
    public function __construct(
        protected readonly object $currentSchool,
        protected readonly array $payload,
        protected readonly string $jobId,
    ) {}
    public function handle(): void
    {
        $systemJob = SystemJob::with('initiatedBy')->find($this->jobId);
        if (!$systemJob) {
            return;
        }

        $schoolSemester = SchoolSemester::where('school_branch_id', $this->currentSchool->id)
            ->with(['semester', 'schoolYear.specialty.level'])
            ->where('id', $this->payload['school_semester_id'])
            ->firstOrFail();

        try {
            $this->process($systemJob, $schoolSemester);
        } catch (AppException $e) {
            $this->failJob($systemJob, $e->getMessage(), $e->getCode(), SemesterTimetableVersion::STATUS_FAILED);
            $this->recordFailureForDrawer($e);
            $this->broadcastFailure($systemJob, $e);
            $this->fail($e);
            Log::error('AppException in process method: ' . $e->getMessage());
            Log::error('Exception details: ' . json_encode([
                'message' => $e->getMessage(),
                'code' => $e->getCode(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString()
            ]));
        } catch (Throwable $e) {
            $this->failJob($systemJob, $e->getMessage(), 500);
            $this->recordFailureForDrawer($e);
            $this->broadcastFailure($systemJob, $e);
            $this->fail($e);
        }
    }
    private function process(SystemJob $systemJob, SchoolSemester $schoolSemester): void
    {
        $this->updateJobProgress($systemJob, 'PROCESSING', 'Gathering Data', 10);

        $branchId    = $this->currentSchool->id;
        $timetableVersionId = $this->startVersion($schoolSemester->id);
        $specialty = $schoolSemester->schoolYear->specialty;
        $requestPayload = $this->payload;

        $this->broadcastGeneration($systemJob, [
            'stage' => 'Gathering Data....',
            'percentage' => 10,
            'details' => 'Fetching teachers, courses, halls, and constraints to prepare for timetable generation.',
        ]);

        $teachers           = $this->getTeachers($branchId, $specialty);
        $teacherIds         = $teachers->pluck('teacher_id')->toArray();
        $systemJob->systemJobEvent()->create(['event_type' => 'info', 'message' => 'Teachers fetched']);

        $teacherCourses     = $this->getTeacherCourses($branchId, $teacherIds, $schoolSemester);
        $systemJob->systemJobEvent()->create(['event_type' => 'info', 'message' => 'Teacher courses fetched']);

        $halls              = $this->getHalls($branchId, $specialty);
        $systemJob->systemJobEvent()->create(['event_type' => 'info', 'message' => 'Halls fetched']);

        $jointCourses       = $this->getJointCourses($schoolSemester);
        $this->checkRequestedAssignments($this->payload['requested_assignments'] ?? [], $teacherCourses, $halls);
        $systemJob->systemJobEvent()->create(['event_type' => 'info', 'message' => 'Joint courses fetched']);

        $this->failOnUserErrors($systemJob, $timetableVersionId, $schoolSemester->id);

        // getHalls returns Hall models, so their key is id.
        $busyPeriods        = app(ActiveCommitments::class)->busyPeriodsForGeneration(
            $branchId,
            $schoolSemester->id,
            $teacherIds,
            $halls->pluck('id')->all(),
            $jointCourses ?? [],
        );
        $systemJob->systemJobEvent()->create(['event_type' => 'info', 'message' => 'Teacher and hall busy periods fetched']);

        $body = $this->buildRequestBody(
            $teachers,
            $busyPeriods,
            $teacherCourses,
            $halls,
            $requestPayload,
            $jointCourses,
        );

        $this->updateJobProgress($systemJob, 'PROCESSING', 'Generating Timetable', 50);

        $this->broadcastGeneration($systemJob, [
            'stage' => 'Generating Timetable....',
            'percentage' => 50,
            'details' => 'Generating the optimal timetable based on gathered data and constraints.',
        ]);

        TimetableContext::setPreferenceMode(false);
        $schedulingEngine = app(SchedularEngine::class);
        $response = app(SchedulerRunRecorder::class)->record('semester', $branchId, $body, fn () => $schedulingEngine->run($body));



        SemesterTimetable::create([
            'school_semester_id' => $schoolSemester->id,
            'timetable_version_id' => $timetableVersionId,
            'school_branch_id' => $this->currentSchool->id,
            'status' => $response->status,
            'timetable_slots' => $response->timetable,
            'request_payload' => $this->payload,
            'scheduler_input' => $body,
            'raw_diagnostics' => [
                "hard" => $response->diagnostics['hard']->toArray(),
                "soft" => $response->diagnostics['soft']->toArray()
            ],
            "raw_suggestions" => $response->suggestions
        ]);

        $version = SemesterTimetableVersion::find($timetableVersionId);
        $version->update(['scheduler_status' => $response->status]);

        $finalStatus = $this->isErrorResponse($response) ? 'FAILED' : 'COMPLETED';

        $this->broadcastGeneration($systemJob, [
            'stage' => 'Interpreting Results....',
            'percentage' => 90,
            'details' => 'Interpreting the results from the timetable generation process.',
            'version' => SemesterTimetableVersion::find($timetableVersionId) ?? null,
        ]);

        try {
            $this->handleDiagnostics($response, $timetableVersionId);
        } catch (Throwable $e) {
            report($e);
            $systemJob->systemJobEvent()->create([
                'event_type' => 'error',
                'message' => 'Diagnostics could not be interpreted: ' . $e->getMessage(),
            ]);
        }

        $this->updateJobProgress($systemJob, $finalStatus, 'Done', 100);
        $this->broadcastCompletion($systemJob, $response, $timetableVersionId);
    }
    private function buildRequestBody(
        Collection $teachers,
        array $busyPeriods,
        Collection $teacherCourses,
        Collection $halls,
        array $requestPayload,
        ?array $jointCourses,
    ): array {
        return [
            'teachers'             => $this->formatTeachers($teachers),
            'teacher_busy_periods' => $busyPeriods['teacher_busy_periods'],
            'teacher_courses'      => $this->formatTeacherCourses($teacherCourses),
            'halls'                => $this->formatHalls($halls),
            'hall_busy_periods'    => $busyPeriods['hall_busy_periods'],
            'soft_constraints'     => $this->buildSoftConstraints($requestPayload),
            'hard_constraints'     => $this->buildHardConstraints($requestPayload, $jointCourses),
        ];
    }
    private function formatTeachers(Collection $teachers): array
    {
        return $teachers->map(fn($t) => [
            'teacher_id' => $t->teacher->id,
            'name'       => $t->teacher->name,
        ])->all();
    }
    private function formatTeacherCourses(Collection $teacherCourses): array
    {
        return $teacherCourses->map(fn($c) => [
            'course_id'     => $c->course->id,
            'course_title'  => $c->course->course_title,
            'course_credit' => $c->course->credit,
            'course_type'   => 'theoretical',
            'teacher_id'    => $c->teacher->id,
            'teacher_name'  => $c->teacher->name,
        ])->all();
    }
    private function formatHalls(Collection $halls): array
    {
        return $halls->map(fn($hall) => [
            'hall_name'     => $hall->name,
            'hall_id'       => $hall->id,
            'hall_capacity' => $hall->capacity,
            'hall_type'     => $hall->types->pluck('name')->all(),
        ])->all();
    }
    private function buildSoftConstraints(array $requestPayload): array
    {
        return array_filter([
            // The request sends it as course_max_daily_frequency.
            'course_daily_frequency'      => $requestPayload['course_max_daily_frequency'] ?? $requestPayload['course_daily_frequency'] ?? null,
            'course_requested_time_slots' => $requestPayload['course_requested_time_slots'] ?? null,
            'hall_requested_time_windows' => $requestPayload['hall_requested_time_windows'] ?? null,
            'requested_assignments'            => $requestPayload['requested_assignments'] ?? null,
            // The request sends it as teacher_max_daily_hours.
            'teacher_daily_hours'              => $requestPayload['teacher_max_daily_hours'] ?? $requestPayload['teacher_daily_hours'] ?? null,
            'teacher_requested_time_windows'   => $requestPayload['teacher_requested_time_windows'] ?? null,
            // The request sends it as teacher_max_weekly_hours.
            'teacher_weekly_hours'             => $requestPayload['teacher_max_weekly_hours'] ?? $requestPayload['teacher_weekly_hours'] ?? null,
            'schedule_periods_per_day'         => $requestPayload['schedule_periods_per_day'] ?? null,
            'schedule_free_periods_per_day'    => $requestPayload['schedule_free_periods_per_day'] ?? null,
            'requested_free_periods'           => $requestPayload['requested_free_periods'] ?? null,
        ], fn($value) => !is_null($value));
    }
    private function buildHardConstraints(array $requestPayload, ?array $jointCourses): array
    {
        return array_filter([
            'required_joint_course_periods'    => $jointCourses,
            'break_period'                     => $requestPayload['break_period'] ?? null,
            'additional_breaks'                => $requestPayload['additional_breaks'] ?? null,
            'operational_period'               => $requestPayload['operational_period'] ?? null,
            'schedule_period_duration_minutes' => $requestPayload['schedule_period_duration_minutes'] ?? null,
        ], fn($value) => !is_null($value));
    }
    private function isErrorResponse(object $response): bool
    {
        return Str::lower($response->status ?? self::ERROR) === self::ERROR;
    }
    private function updateJobProgress(SystemJob $systemJob, string $status, string $stage, int $progress): void
    {
        $systemJob->update([
            'status'     => $status,
            'stage'      => $stage,
            'progress'   => $progress,
            'finished_at' => in_array($status, ['COMPLETED', 'FAILED'], true) ? Carbon::now() : null,
            'updated_at' => Carbon::now(),
        ]);
    }
    private function handleDiagnostics(
        object $schedulerResponse,
        string $timetableVersionId
    ): void {
        $status = $schedulerResponse->status ?? self::ERROR;

        if ($status === self::OPTIMAL) {
            return;
        }
        $isError = $status === self::ERROR;
        $isPartial = $status === self::PARTIAL;

        if ($isError || $isPartial) {
            $rawDiagnostics = $isError
                ? $schedulerResponse->diagnostics['hard']->toArray() ?? null
                : $schedulerResponse->diagnostics['soft']->toArray() ?? null;

            DiagnosticContext::setSchool($this->currentSchool);
            DiagnosticContext::setVersion($timetableVersionId);
            $diagnosticResponseBuilder = app(DiagnosticResponseBuilder::class);
            $diagnostics = $diagnosticResponseBuilder->build($rawDiagnostics);
            $semesterTimetable =  SemesterTimetable::where("school_branch_id", $this->currentSchool->id)
                ->where("timetable_version_id", $timetableVersionId)
                ->first();
            if ($semesterTimetable) {
                $semesterTimetable->update([
                    'parsed_diagnostics' => $diagnostics
                ]);
            }
        }
    }
    private function failJob(SystemJob $systemJob, string $message, int|string $code, string $versionStatus = SemesterTimetableVersion::STATUS_ERROR): void
    {
        $systemJob->update([
            'status'        => 'FAILED',
            'stage'         => 'Failed',
            'progress'      => 0,
            'error_code'    => (string) $code,
            'error_message' => $message,
            'finished_at'   => Carbon::now(),
            'updated_at'    => Carbon::now(),
        ]);

        $systemJob->systemJobEvent()->create([
            'event_type' => 'error',
            'message'    => $message,
        ]);

        $this->finishVersion($versionStatus);
    }
    public function failed(Throwable $exception): void
    {
        $errorSource = $this->getErrorSource($exception);

        Log::error("GenerateFixedSemesterTimetable job [{$this->jobId}] permanently failed.", [
            'exception' => $exception->getMessage(),
            'error_source' => $errorSource,
            'error_file' => $exception->getFile(),
            'error_line' => $exception->getLine(),
            'error_trace' => $exception->getTraceAsString(),
            'school_id' => $this->currentSchool->id,
            'payload'   => $this->payload,
        ]);

        $systemJob = SystemJob::with('initiatedBy')->find($this->jobId);

        if ($systemJob) {
            $alreadyReported = $systemJob->status === 'FAILED';
            $this->recordFailureForDrawer($exception);
            $this->failJob($systemJob, $exception->getMessage(), 500);

            if (!$alreadyReported) {
                $this->broadcastFailure($systemJob, $exception);
            }
        }
    }
    private function getErrorSource(Throwable $exception): string
    {
        $trace = $exception->getTrace();

        if (isset($trace[0])) {
            $class = $trace[0]['class'] ?? 'Unknown';
            $method = $trace[0]['function'] ?? 'Unknown';

            if ($class === self::class || str_contains($class, 'GenerateFixedSemesterTimetable')) {
                return "Job method: {$class}@{$method}";
            }
        }

        foreach ($trace as $index => $frame) {
            $class = $frame['class'] ?? '';
            $method = $frame['function'] ?? '';

            if (str_contains($class, 'Controller')) {
                return "Controller: {$class}@{$method} (trace index: {$index})";
            }

            if (str_contains($class, 'Service')) {
                return "Service: {$class}@{$method} (trace index: {$index})";
            }

            if (str_contains($class, 'Repository')) {
                return "Repository: {$class}@{$method} (trace index: {$index})";
            }

            if (str_contains($class, 'Job')) {
                return "Job: {$class}@{$method} (trace index: {$index})";
            }
        }
        $firstFrame = $trace[0] ?? null;
        if ($firstFrame) {
            return sprintf(
                "Frame 0: %s@%s (line: %s)",
                $firstFrame['class'] ?? 'Unknown',
                $firstFrame['function'] ?? 'Unknown',
                $firstFrame['line'] ?? 'Unknown'
            );
        }

        return "Unknown source (no trace available)";
    }
}
