<?php

namespace App\Services\CourseMaterial;

use App\Models\CourseMaterial\CourseMaterial;
use App\Models\CourseMaterial\CourseMaterialUpload;

/**
 * Removes what uploads and deletions left in storage: files of uploads that
 * were never finished, files sent again with an old link, and files of
 * deleted materials that storage could not delete at the time.
 */
class MaterialCleanup
{
    /** An upload that started just before its link ended may still be arriving. */
    private const GRACE_MINUTES = 60;

    public function __construct(private MaterialStorage $storage, private CourseMaterialService $materials) {}

    /** @return array{uploads: int, files: int} how many were cleaned */
    public function run(int $limit = 500): array
    {
        $cleaned = ['uploads' => 0, 'files' => 0];

        $over = CourseMaterialUpload::whereNull('cleaned_at')
            ->where('expires_at', '<', now()->subMinutes(self::GRACE_MINUTES))
            ->orderBy('expires_at')->limit($limit)->get();
        foreach ($over as $upload) {
            CourseMaterialUpload::whereKey($upload->id)
                ->whereIn('status', [CourseMaterialUpload::PENDING, CourseMaterialUpload::VERIFYING])
                ->update(['status' => CourseMaterialUpload::EXPIRED]);
            // A copy that was made just before a crash, with no material for it.
            $unused = ! CourseMaterial::withTrashed()->whereKey($upload->id)->exists();
            if ($this->storage->tryDelete($upload->upload_key) && (! $unused || $this->storage->tryDelete($upload->object_key))) {
                CourseMaterialUpload::whereKey($upload->id)->update(['cleaned_at' => now()]);
                $cleaned['uploads']++;
            }
        }

        foreach (CourseMaterial::onlyTrashed()->whereNull('file_deleted_at')->orderBy('deleted_at')->limit($limit)->get() as $material) {
            $cleaned['files'] += $this->materials->deleteFile($material) ? 1 : 0;
        }

        CourseMaterialUpload::whereNotNull('cleaned_at')
            ->where('cleaned_at', '<', now()->subDays(config('course_materials.keep_sessions_days')))
            ->delete();

        return $cleaned;
    }
}
