<?php

namespace App\Jobs\SemesterTimetable\Concerns;

use App\Exceptions\AppException;
use App\Models\Job\SystemJob;
use App\Models\SemesterTimetable\SemesterTimetableError;
use App\Models\SemesterTimetable\SemesterTimetableVersion;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * Setup problems found while gathering generation data (for example a joint
 * course with no time set). They are collected, then reported together: the
 * version is marked failed, the errors are stored for the errors drawer, and a
 * final "Validation Failed" event is broadcast.
 *
 * Needs BroadcastsTimetableGeneration, $currentSchool and $payload.
 */
trait CollectsUserErrors
{
    private ?Collection $collectedUserErrors = null;
    private bool $userErrorsStored = false;

    protected function userErrors(): Collection
    {
        return $this->collectedUserErrors ??= collect();
    }

    protected function addUserError(string $title, string $description, array $params = []): void
    {
        $this->userErrors()->push([
            'title' => $title,
            'description' => $description,
            'additional_params' => $params,
        ]);
    }

    protected function hasUserErrors(): bool
    {
        return $this->userErrors()->isNotEmpty();
    }

    /** Stored in Mongo; the errors drawer reads them back for a failed version. */
    protected function storeUserErrors(string $versionId, string $schoolSemesterId, array $errors): void
    {
        $this->userErrorsStored = true;

        SemesterTimetableError::create([
            'id' => Str::uuid()->toString(),
            'school_semester_id' => $schoolSemesterId,
            'timetable_version_id' => $versionId,
            'school_branch_id' => $this->currentSchool->id,
            'status' => 'failed',
            'request_payload' => $this->payload,
            'errors' => $errors,
        ]);
    }

    /**
     * @throws AppException when any user error was collected.
     */
    protected function failOnUserErrors(SystemJob $systemJob, string $versionId, string $schoolSemesterId): void
    {
        if (!$this->hasUserErrors()) {
            return;
        }

        $errors = $this->userErrors()->toArray();
        $errorCount = count($errors);

        $this->storeUserErrors($versionId, $schoolSemesterId, $errors);

        $version = SemesterTimetableVersion::find($versionId);
        $version?->update(['scheduler_status' => SemesterTimetableVersion::STATUS_FAILED]);

        $this->broadcastGeneration($systemJob, [
            'stage' => 'Validation Failed',
            'percentage' => 100,
            'status' => 'failed',
            'details' => "Timetable generation failed due to {$errorCount} issue(s)",
            'errors' => $errors,
            'error_count' => $errorCount,
            'version' => $version,
        ]);

        $this->finalEventBroadcasted = true;

        throw new AppException(
            "Validation Process Failed: {$errorCount} error(s) found",
            422,
            'Validation Error',
            'Please fix the following issues'
        );
    }

    /**
     * Whether this run already stored problems for the version. Errors of
     * earlier runs are deleted when a run starts, so any left belong to this
     * run. Laravel calls failed() on a fresh copy of the job, which does not
     * know what the copy that ran stored; without this check it would store
     * a single summary over the list of problems, and the drawer only reads
     * the latest one.
     */
    protected function errorsAlreadyStored(string $versionId): bool
    {
        try {
            return SemesterTimetableError::where('school_branch_id', $this->currentSchool->id)
                ->where('timetable_version_id', $versionId)
                ->exists();
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * A failure that was not a collected setup problem (a thrown AppException
     * or an unexpected crash) is stored too, so the errors drawer explains why
     * the version failed instead of showing nothing. Internal details of
     * unexpected errors are not shown to the user.
     */
    protected function recordFailureForDrawer(Throwable $exception): void
    {
        $versionId = $this->versionId ?? ($this->payload['version_id'] ?? null);
        $schoolSemesterId = $this->payload['school_semester_id'] ?? null;

        if ($this->userErrorsStored || !$versionId || !$schoolSemesterId || $this->errorsAlreadyStored($versionId)) {
            return;
        }

        $error = $exception instanceof AppException
            ? [
                'title' => $exception->getTitle() ?: 'Timetable Generation Failed',
                'description' => $exception->getDescription() ?: $exception->getMessage(),
                'additional_params' => array_filter(['path' => $exception->getPath()]),
            ]
            : [
                'title' => 'Timetable Generation Failed',
                'description' => 'Something went wrong while generating the timetable. Please try again, and contact support if it keeps happening.',
                'additional_params' => ['reason' => 'unexpected_error'],
            ];

        try {
            $this->storeUserErrors($versionId, $schoolSemesterId, [$error]);
        } catch (Throwable $storeException) {
            report($storeException);
        }
    }
}
