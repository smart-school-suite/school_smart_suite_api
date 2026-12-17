<?php

namespace App\Services\SemesterTimetable;

use App\Exceptions\AppException;
use App\Models\SemesterTimetable\SemesterTimetable;
use App\Models\SemesterTimetable\SemesterTimetableDiagnostic;
use App\Models\SemesterTimetable\SemesterTimetableError;
use App\Models\SemesterTimetable\SemesterTimetableVersion;
use Carbon\Carbon;

class SemesterTimetableVersionService
{
    public const EMPTY_CONSTRAINTS = ['configured' => []];

    public function getVersionSchoolSemesterId(object $currentSchool, string $schoolSemesterId)
    {
        $versions = SemesterTimetableVersion::where("school_branch_id", $currentSchool->id)
            ->where("school_semester_id", $schoolSemesterId)
            ->withExists('timeTableSlot as is_active')
            ->orderBy('created_at', 'desc')
            ->get();

        $latestId = $versions->first()?->id;

        return $versions->map(function ($version) use ($latestId) {
            return [
                'id' => $version->id,
                'version_number' => $version->version_number,
                'label' => $version->label,
                'scheduler_status' => $version->scheduler_status,
                'is_latest' => $version->id === $latestId,
                // The published timetable: its slots are what students see.
                'is_active' => (bool) $version->is_active,
                ...$this->constraintSummary($version),
                'created_at' => $version->created_at,
                'updated_at' => $version->updated_at,
            ];
        });
    }
    /**
     * A new version starts empty, or with the constraint settings of an
     * earlier version of the same school (`copy_from_version_id`).
     */
    public function createVersion(object $currentSchool, array $data)
    {
        $constraints = null;
        if (!empty($data['copy_from_version_id'])) {
            $constraints = $this->findVersion($currentSchool, $data['copy_from_version_id'])->constraints;
        }

        $version = SemesterTimetableVersion::createNext(
            $currentSchool->id,
            $data['school_semester_id'],
            SemesterTimetableVersion::STATUS_PENDING
        );
        // An explicit empty snapshot tells the client the version was started
        // empty on purpose (null is a version from before settings were saved).
        $version->update(['constraints' => $constraints ?? self::EMPTY_CONSTRAINTS]);

        return $version;
    }

    /** The settings a version is configured with and the ones it was generated with. */
    public function getConstraints(object $currentSchool, string $versionId): array
    {
        $version = $this->findVersion($currentSchool, $versionId);

        return [
            'version_id' => $version->id,
            'constraints' => $version->constraints,
            'generated_constraints' => $version->generated_constraints,
            ...$this->constraintSummary($version),
        ];
    }

    public function saveConstraints(object $currentSchool, string $versionId, ?array $constraints): array
    {
        $version = $this->findVersion($currentSchool, $versionId);
        $version->update(['constraints' => $constraints ?? self::EMPTY_CONSTRAINTS]);

        return $this->getConstraints($currentSchool, $versionId);
    }

    /** What the version list shows about a version's settings. */
    private function constraintSummary(SemesterTimetableVersion $version): array
    {
        $configured = array_values($version->constraints['configured'] ?? []);
        $generated = $version->generated_constraints;

        return [
            'configured_constraints' => $configured,
            'has_generated_constraints' => $generated !== null,
            // Settings edited after the timetable was generated: the result
            // shown no longer matches them.
            'constraints_changed' => $generated !== null
                && $this->comparable($version->constraints) != $this->comparable($generated),
        ];
    }

    private function comparable(?array $snapshot): array
    {
        return [
            'hard_constraints' => $snapshot['hard_constraints'] ?? [],
            'soft_constraints' => $snapshot['soft_constraints'] ?? [],
        ];
    }

    private function findVersion(object $currentSchool, string $versionId): SemesterTimetableVersion
    {
        $version = SemesterTimetableVersion::where('school_branch_id', $currentSchool->id)->find($versionId);
        if (!$version) {
            throw new AppException(
                "Timetable Version Not Found",
                404,
                "Timetable Version Not Found",
                "The timetable version you are trying to access does not exist or has been deleted."
            );
        }

        return $version;
    }

    /**
     * Deletes a version with its slots, settings and generation results. The
     * active (published) version and one still generating are kept: deleting
     * them would take the timetable from students or orphan a running job.
     */
    public function deleteVersion(object $currentSchool, string $versionId)
    {
        $version = SemesterTimetableVersion::where("school_branch_id", $currentSchool->id)
            ->withExists('timeTableSlot as is_active')
            ->find($versionId);
        if (!$version) {
            throw new AppException(
                "Timetable Version Not Found",
                404,
                "Not Found",
                "The Timetable Version Your Trying to delete was not found please ensure that it has not been deleted and try again"
            );
        }
        if ($version->scheduler_status === SemesterTimetableVersion::STATUS_GENERATING) {
            throw new AppException(
                "Timetable Version Is Generating",
                409,
                "Version Is Still Generating",
                "{$version->label} is still being generated. Wait for generation to finish, then delete it."
            );
        }
        if ($version->is_active) {
            throw new AppException(
                "Active Timetable Version Can't Be Deleted",
                409,
                "Version Is Active",
                "{$version->label} is the timetable students and teachers see. Activate another version first, then delete this one."
            );
        }

        $version->delete();
        $this->purgeGenerationResults($version->id);

        return $version->only(['id', 'label', 'version_number']);
    }

    /** Generation results are kept in MongoDB; a failure there doesn't undo the delete. */
    protected function purgeGenerationResults(string $versionId): void
    {
        foreach ([SemesterTimetable::class, SemesterTimetableError::class, SemesterTimetableDiagnostic::class] as $model) {
            try {
                $model::forVersion($versionId)->delete();
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
    }

    public function getTimetableSlotsVersionId(string $versionId, object $currentSchool)
    {
        $timetableVersion = SemesterTimetableVersion::where("school_branch_id", $currentSchool->id)
            ->with([
                'timeTableSlot.course.types',
                'timeTableSlot.teacher',
                'timeTableSlot.hall.types'
            ])
            ->find($versionId);

        if (!$timetableVersion) {
            throw new AppException(
                "Timetable version not found.",
                404,
                "Timetable Version Not Found",
                "The timetable version you are trying to access does not exist or has been deleted."
            );
        }

        $slots = $timetableVersion->timeTableSlot;

        $formattedSlots = $slots
            ->groupBy('day_of_week')
            ->map(function ($daySlots, $day) {
                return [
                    'day' => $day,
                    'slots' => $daySlots
                        ->sortBy(fn($slot) => $slot->start_time ? Carbon::parse($slot->start_time)->timestamp : PHP_INT_MAX)
                        ->values()
                        ->map(function ($slot) {
                            return [
                                'id' => $slot->id ?? null,
                                'day' => $slot->day_of_week ?? null,

                                'start_time' => $slot->start_time ? Carbon::parse($slot->start_time)->format('H:i') : null,
                                'end_time' => $slot->end_time ? Carbon::parse($slot->end_time)->format('H:i') : null,
                                'break' => (bool) ($slot->break ?? false),

                                'teacher_id' => $slot->teacher_id ?? null,
                                'teacher_name' => $slot->teacher?->name ?? null,
                                'teacher_avatar' => $slot->teacher?->profile_picture ?? null,

                                'course_id' => $slot->course_id ?? null,
                                'course_title' => $slot->course?->course_title ?? null,
                                'course_code' => $slot->course?->course_code ?? null,
                                'course_types' => $slot->course?->types->pluck('name')->toArray() ?? [],

                                'hall_id' => $slot->hall_id ?? null,
                                'hall_name' => $slot->hall?->name ?? null,
                                'hall_types' => $slot->hall?->types->pluck('name')->toArray() ?? [],
                                'hall_location' => $slot->hall?->location ?? null,
                            ];
                        }),
                ];
            })
            ->values();

        return [
            'version' => $timetableVersion->only(['id', 'version_number', 'label', 'scheduler_status']),
            'timetable' => $formattedSlots,
        ];
    }
}
