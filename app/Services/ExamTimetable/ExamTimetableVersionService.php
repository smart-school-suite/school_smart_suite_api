<?php

namespace App\Services\ExamTimetable;

use App\Exceptions\AppException;
use App\Models\ExamTimetable\ExamTimetableVersion;
use App\Services\ExamTimetable\Support\VersionSettings;

class ExamTimetableVersionService
{
    public function getVersionExamId(object $currentSchool, string $examId)
    {
        $versions = ExamTimetableVersion::where("school_branch_id", $currentSchool->id)
            ->where("exam_id", $examId)
            ->withCount('examTimetableSlot')
            ->orderBy('created_at', 'desc')
            ->get();

        $latestId = $versions->first()?->id;

        return $versions->map(fn(ExamTimetableVersion $version) => [
            'id' => $version->id,
            'version_number' => $version->version_number,
            'label' => $version->label,
            'scheduler_status' => $version->scheduler_status,
            'is_latest' => $version->id === $latestId,
            // The version in use: activation writes its sessions to the exam's slots.
            'is_active' => $version->exam_timetable_slot_count > 0,
            ...VersionSettings::summary($version),
            'created_at' => $version->created_at,
            'updated_at' => $version->updated_at,
        ])->values();
    }

    /**
     * A new version starts with the given settings, the settings of an earlier
     * version of the same exam (`copy_from_version_id`), or none.
     */
    public function createVersion(object $currentSchool, array $data)
    {
        $settings = $data['settings'] ?? null;
        if (!$settings && !empty($data['copy_from_version_id'])) {
            $source = $this->findVersion($currentSchool, $data['copy_from_version_id']);
            if ($source->exam_id !== $data['exam_id']) {
                throw new AppException(
                    "Version {$source->id} belongs to another exam.",
                    422,
                    "Version Of Another Exam",
                    "Settings can only be copied from a version of the same exam."
                );
            }
            $settings = $source->settings;
        }

        $version = ExamTimetableVersion::createNext($currentSchool->id, $data['exam_id']);
        $version->update(['settings' => $settings]);

        return $version;
    }

    public function getSettings(object $currentSchool, string $versionId): array
    {
        return VersionSettings::show($this->findVersion($currentSchool, $versionId));
    }

    public function saveSettings(object $currentSchool, string $versionId, ?array $settings): array
    {
        $version = $this->findVersion($currentSchool, $versionId);
        $version->update(['settings' => $settings]);

        return VersionSettings::show($version);
    }

    /**
     * Deletes a version with its settings and generation results. The active
     * version and one still generating are kept: deleting them would take the
     * timetable from students or orphan a running job.
     */
    public function deleteVersion(object $currentSchool, string $versionId)
    {
        $version = $this->findVersion($currentSchool, $versionId);

        if ($version->examTimetableSlot()->exists()) {
            throw new AppException(
                "Exam timetable version {$versionId} is active and cannot be deleted.",
                422,
                "Version In Use",
                "This version is the active exam timetable. Activate another version first, then delete this one."
            );
        }
        if ($version->scheduler_status === ExamTimetableVersion::STATUS_GENERATING) {
            throw new AppException(
                "Exam timetable version {$versionId} is still generating.",
                422,
                "Version Is Generating",
                "This version is still being generated. Wait for generation to finish, then delete it."
            );
        }

        $version->delete();
        return $version;
    }

    private function findVersion(object $currentSchool, string $versionId): ExamTimetableVersion
    {
        return ExamTimetableVersion::where('school_branch_id', $currentSchool->id)->find($versionId)
            ?? throw new AppException(
                "Timetable Version Not Found",
                404,
                "Not Found",
                "The exam timetable version you are looking for was not found. It may have been deleted."
            );
    }
}
