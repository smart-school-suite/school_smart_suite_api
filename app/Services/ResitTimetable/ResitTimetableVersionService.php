<?php

namespace App\Services\ResitTimetable;

use App\Exceptions\AppException;
use App\Models\ResitTimetable\ResitTimetableVersion;
use App\Services\ExamTimetable\Support\VersionSettings;

class ResitTimetableVersionService
{
    public function versionsFor(object $currentSchool, string $resitExamId)
    {
        $versions = ResitTimetableVersion::where('school_branch_id', $currentSchool->id)
            ->where('resit_exam_id', $resitExamId)
            ->withCount('slots')
            ->orderBy('created_at', 'desc')
            ->get();

        $latestId = $versions->first()?->id;

        return $versions->map(fn(ResitTimetableVersion $version) => [
            'id' => $version->id,
            'version_number' => $version->version_number,
            'label' => $version->label,
            'scheduler_status' => $version->scheduler_status,
            'is_latest' => $version->id === $latestId,
            'is_active' => $version->slots_count > 0,
            ...VersionSettings::summary($version),
            'created_at' => $version->created_at,
            'updated_at' => $version->updated_at,
        ])->values();
    }

    /**
     * A new version starts with the given settings, the settings of an earlier
     * version of the same resit exam (`copy_from_version_id`), or none.
     */
    public function createVersion(object $currentSchool, array $data): ResitTimetableVersion
    {
        $settings = $data['settings'] ?? null;
        if (!$settings && !empty($data['copy_from_version_id'])) {
            $source = $this->findVersion($currentSchool, $data['copy_from_version_id']);
            if ($source->resit_exam_id !== $data['resit_exam_id']) {
                throw new AppException(
                    "Version {$source->id} belongs to another resit exam.",
                    422,
                    'Version Of Another Resit Exam',
                    'Settings can only be copied from a version of the same resit exam.'
                );
            }
            $settings = $source->settings;
        }

        $version = ResitTimetableVersion::createNext($currentSchool->id, $data['resit_exam_id']);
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

    public function deleteVersion(object $currentSchool, string $versionId): ResitTimetableVersion
    {
        $version = $this->findVersion($currentSchool, $versionId);

        if ($version->slots()->exists()) {
            throw new AppException(
                "Resit timetable version {$versionId} is active and cannot be deleted.",
                422,
                'Version In Use',
                'This version is the active resit timetable. Activate another version first, then delete this one.'
            );
        }
        if ($version->scheduler_status === ResitTimetableVersion::STATUS_GENERATING) {
            throw new AppException(
                "Resit timetable version {$versionId} is still generating.",
                422,
                'Version Is Generating',
                'This version is still being generated. Wait for generation to finish, then delete it.'
            );
        }

        $version->delete();
        return $version;
    }

    private function findVersion(object $currentSchool, string $versionId): ResitTimetableVersion
    {
        return ResitTimetableVersion::where('school_branch_id', $currentSchool->id)->find($versionId)
            ?? throw new AppException(
                'Timetable Version Not Found',
                404,
                'Not Found',
                'The resit timetable version you are looking for was not found. It may have been deleted.'
            );
    }
}
