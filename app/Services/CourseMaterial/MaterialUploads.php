<?php

namespace App\Services\CourseMaterial;

use App\Exceptions\AppException;
use App\Models\AcademicYear\SchoolAcademicYear;
use App\Models\CourseMaterial\CourseMaterial;
use App\Models\CourseMaterial\CourseMaterialUpload;
use App\Models\Courses;
use App\Models\Teacher;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Uploading a course material, straight from the phone to R2:
 *
 *   start()    checks the teacher, the course and the announced file, and
 *              signs a link to a temporary place;
 *   (the app sends the file to that link)
 *   complete() looks at the file that really arrived, moves it to where it
 *              is kept, and only then creates the material.
 *
 * Every step can be repeated: a phone that lost the answer asks again and
 * gets the same upload, or the same material.
 */
class MaterialUploads
{
    /** After this long, a check that never ended (a crash) may be started again. */
    private const CLAIM_MINUTES = 5;

    public function __construct(
        private MaterialAccess $access,
        private MaterialStorage $storage,
        private MaterialLimits $limits,
    ) {}

    /**
     * @param  array  $data  see StartMaterialUploadRequest
     * @return array{upload: CourseMaterialUpload, target: ?array, material: ?CourseMaterial} target is null once the file is in
     */
    public function start(Teacher $teacher, string $courseId, array $data): array
    {
        $course = $this->access->taughtCourse($teacher, $courseId);
        $extension = $this->checkAnnounced($course, $data);

        $upload = $this->find($teacher, $data['client_upload_id']) ?? $this->create($teacher, $course, $extension, $data);
        if ($upload->course_id !== $course->id || $upload->size_bytes !== (int) $data['size_bytes'] || $upload->extension !== $extension) {
            throw new AppException('UPLOAD_MISMATCH', 409, 'Different File', 'This upload was started with another file. Please choose the file again.');
        }

        if ($upload->status === CourseMaterialUpload::COMPLETED) {
            return ['upload' => $upload, 'target' => null, 'material' => $this->materialOf($upload)];
        }
        $this->ensureOpen($upload);

        $until = now()->addMinutes(config('course_materials.upload_url_minutes'))->min($upload->expires_at);

        return [
            'upload' => $upload,
            'target' => ['method' => 'PUT', ...$this->storage->uploadUrl($upload->upload_key, $upload->mime_type, $upload->size_bytes, $until), 'expires_at' => $until->toIso8601String()],
            'material' => null,
        ];
    }

    /** Checks the file that arrived and makes it a material. Asking twice gives the same material. */
    public function complete(Teacher $teacher, string $uploadId): CourseMaterial
    {
        $upload = $this->own($teacher, $uploadId);
        $course = $this->access->taughtCourse($teacher, $upload->course_id);

        $upload = $this->claim($upload);
        if ($upload->status === CourseMaterialUpload::COMPLETED) {
            return $this->materialOf($upload);
        }

        try {
            $stored = $this->verify($upload);
            $this->storage->keep($upload->upload_key, $upload->object_key, $stored->etag, $upload->mime_type);
        } catch (Throwable $e) {
            // Refused for good, or the storage or the phone's connection failed: then it can be tried again.
            $refused = $e instanceof RejectedFile;
            if ($this->release($upload, $refused ? CourseMaterialUpload::FAILED : CourseMaterialUpload::PENDING, $e->getMessage()) && $refused) {
                $this->storage->tryDelete($upload->upload_key);
            }
            throw $e;
        }

        try {
            $material = $this->save($upload, $course, $stored);
        } catch (Throwable $e) {
            // Nothing points at the kept copy. Deleted while the upload is still ours, so no other attempt relies on it.
            if ($this->holds($upload) && ! CourseMaterial::withTrashed()->whereKey($upload->id)->exists()) {
                $this->storage->tryDelete($upload->object_key);
            }
            $this->release($upload, CourseMaterialUpload::PENDING, 'SAVE_FAILED');
            throw $e;
        }

        $this->storage->tryDelete($upload->upload_key);
        Log::info('Course material uploaded', ['material_id' => $material->id, 'course_id' => $material->course_id, 'teacher_id' => $teacher->id, 'school_branch_id' => $material->school_branch_id, 'size_bytes' => $material->size_bytes]);

        return $material;
    }

    /** Gives up an upload that is not finished. */
    public function cancel(Teacher $teacher, string $uploadId): void
    {
        $upload = $this->own($teacher, $uploadId);
        $cancelled = CourseMaterialUpload::whereKey($upload->id)->where('status', CourseMaterialUpload::PENDING)
            ->update(['status' => CourseMaterialUpload::CANCELLED]);
        if ($cancelled) {
            $this->storage->tryDelete($upload->upload_key);

            return;
        }
        $upload->refresh();
        if ($upload->status === CourseMaterialUpload::VERIFYING) {
            throw $this->beingChecked();
        }
        if ($upload->status === CourseMaterialUpload::COMPLETED) {
            throw new AppException('UPLOAD_COMPLETED', 409, 'Already Uploaded', 'This file has already been uploaded. Delete the material instead.');
        }
    }

    /** The announced file, before anything is stored. What arrives is checked again in verify(). */
    private function checkAnnounced(Courses $course, array $data): string
    {
        $limits = $this->limits->for($course->school_branch_id);
        $extension = MaterialFileTypes::extensionOf($data['filename']);
        if (! $extension || ! in_array($extension, $limits['extensions'], true) || strtolower($data['mime_type']) !== MaterialFileTypes::MIME_TYPES[$extension]) {
            throw new AppException('FILE_TYPE_NOT_ALLOWED', 422, 'File Type Not Allowed', 'You can share ' . strtoupper(implode(', ', $limits['extensions'])) . ' files.');
        }
        if ($data['size_bytes'] > $limits['max_file_size']) {
            throw new AppException('FILE_TOO_LARGE', 422, 'File Too Large', 'Files can be up to ' . intdiv($limits['max_file_size'], 1024 * 1024) . ' MB.');
        }

        return $extension;
    }

    private function create(Teacher $teacher, Courses $course, string $extension, array $data): CourseMaterialUpload
    {
        $open = CourseMaterialUpload::where('teacher_id', $teacher->id)
            ->whereIn('status', [CourseMaterialUpload::PENDING, CourseMaterialUpload::VERIFYING])
            ->where('expires_at', '>', now())
            ->count();
        if ($open >= config('course_materials.max_open_uploads')) {
            throw new AppException('TOO_MANY_UPLOADS', 429, 'Too Many Uploads', 'Finish or cancel some of your uploads before starting another.');
        }

        $id = (string) Str::uuid();
        $filename = MaterialFileTypes::safeName($data['filename'], $extension);
        $upload = (new CourseMaterialUpload)->forceFill([
            'id' => $id,
            'school_branch_id' => $course->school_branch_id,
            'course_id' => $course->id,
            'teacher_id' => $teacher->id,
            'client_upload_id' => $data['client_upload_id'],
            'title' => trim($data['title'] ?? '') ?: mb_substr(pathinfo($filename, PATHINFO_FILENAME), 0, 150),
            'description' => trim($data['description'] ?? '') ?: null,
            'publish' => $data['publish'] ?? true,
            'original_filename' => $filename,
            'extension' => $extension,
            'mime_type' => MaterialFileTypes::MIME_TYPES[$extension],
            'size_bytes' => $data['size_bytes'],
            // Only ids: nothing the app sends is part of a key.
            'upload_key' => "course-material-uploads/{$id}.{$extension}",
            'object_key' => "schools/{$course->school_branch_id}/courses/{$course->id}/materials/{$id}.{$extension}",
            'status' => CourseMaterialUpload::PENDING,
            'expires_at' => now()->addMinutes(config('course_materials.upload_session_minutes')),
        ]);

        try {
            $upload->save();
        } catch (UniqueConstraintViolationException $e) {
            // The same request, sent twice at once.
            return $this->find($teacher, $data['client_upload_id']) ?? throw $e;
        }

        return $upload;
    }

    /** Takes the upload for checking; only one request at a time can. A finished one is returned as it is. */
    private function claim(CourseMaterialUpload $upload): CourseMaterialUpload
    {
        return DB::transaction(function () use ($upload) {
            $locked = CourseMaterialUpload::whereKey($upload->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === CourseMaterialUpload::COMPLETED) {
                return $locked;
            }
            if ($locked->status === CourseMaterialUpload::VERIFYING && $locked->claimed_at?->gt(now()->subMinutes(self::CLAIM_MINUTES))) {
                throw $this->beingChecked();
            }
            $this->ensureOpen($locked);
            $locked->forceFill(['status' => CourseMaterialUpload::VERIFYING, 'claimed_at' => now(), 'failure_code' => null])->save();

            return $locked;
        });
    }

    /** The file that arrived, when it is the announced document. */
    private function verify(CourseMaterialUpload $upload): StoredObject
    {
        $stored = $this->storage->describe($upload->upload_key);
        if (! $stored) {
            throw new AppException('FILE_NOT_RECEIVED', 409, 'File Not Received', 'The file did not arrive. Please send it again.');
        }
        if ($stored->size !== $upload->size_bytes || $stored->size > $this->limits->for($upload->school_branch_id)['max_file_size']) {
            throw new RejectedFile('FILE_SIZE_MISMATCH', 'The file that arrived is not the one you chose. Please upload it again.');
        }
        if ($stored->mimeType !== $upload->mime_type) {
            throw new RejectedFile('FILE_TYPE_MISMATCH', 'The file that arrived is not the one you chose. Please upload it again.');
        }

        $problem = MaterialFileInspector::problem($upload->extension, $stored->size, fn (int $offset, int $length) => $this->storage->read($upload->upload_key, $stored->etag, $offset, $length));
        if ($problem) {
            $kind = strtoupper($upload->extension);
            throw new RejectedFile($problem, match ($problem) {
                MaterialFileInspector::HAS_MACROS => "This {$kind} file contains macros, which are not allowed. Save a copy without macros and upload that.",
                MaterialFileInspector::PROTECTED => 'This file is protected with a password. Remove the password and upload it again.',
                default => "This is not a valid {$kind} file. It may be damaged, or have been renamed from another type.",
            });
        }

        return $stored;
    }

    private function save(CourseMaterialUpload $upload, Courses $course, StoredObject $stored): CourseMaterial
    {
        return DB::transaction(function () use ($upload, $course, $stored) {
            $locked = CourseMaterialUpload::whereKey($upload->id)->lockForUpdate()->first();
            if (! $locked || ! $this->sameClaim($locked, $upload)) {
                throw $this->beingChecked();
            }

            $material = (new CourseMaterial)->forceFill([
                'id' => $upload->id,
                ...$upload->only(['school_branch_id', 'course_id', 'teacher_id', 'title', 'description', 'original_filename', 'object_key', 'mime_type', 'extension']),
                'system_academic_year_id' => $this->academicYear($course),
                'size_bytes' => $stored->size,
            ])->setPublished($upload->publish);
            $material->save();
            $locked->forceFill(['status' => CourseMaterialUpload::COMPLETED, 'completed_at' => now()])->save();

            return $material;
        });
    }

    /** The school year the course's classes are in today, else their latest one. */
    private function academicYear(Courses $course): ?string
    {
        $years = SchoolAcademicYear::where('school_branch_id', $course->school_branch_id)
            ->whereIn('specialty_id', $course->specialties()->pluck('specialties.id'))
            ->whereDate('start_date', '<=', now())
            ->orderByDesc('start_date')
            ->get(['system_academic_year_id', 'end_date']);

        return ($years->first(fn ($year) => $year->end_date?->endOfDay()->gte(now())) ?? $years->first())?->system_academic_year_id;
    }

    /** Ends our claim with the given status. False when another request has taken over. */
    private function release(CourseMaterialUpload $upload, string $status, string $code): bool
    {
        return CourseMaterialUpload::whereKey($upload->id)
            ->where('status', CourseMaterialUpload::VERIFYING)
            ->where('claimed_at', $upload->claimed_at)
            ->update(['status' => $status, 'claimed_at' => null, 'failure_code' => mb_substr($code, 0, 60)]) > 0;
    }

    private function holds(CourseMaterialUpload $upload): bool
    {
        $now = CourseMaterialUpload::find($upload->id);

        return $now && $this->sameClaim($now, $upload);
    }

    private function sameClaim(CourseMaterialUpload $now, CourseMaterialUpload $ours): bool
    {
        return $now->status === CourseMaterialUpload::VERIFYING && $now->claimed_at?->getTimestamp() === $ours->claimed_at?->getTimestamp();
    }

    private function ensureOpen(CourseMaterialUpload $upload): void
    {
        $open = in_array($upload->status, [CourseMaterialUpload::PENDING, CourseMaterialUpload::VERIFYING], true);
        if (! $open || $upload->expires_at->isPast()) {
            throw new AppException('UPLOAD_CLOSED', 410, 'Upload Expired', 'This upload is no longer open. Please start it again.');
        }
    }

    private function find(Teacher $teacher, string $clientUploadId): ?CourseMaterialUpload
    {
        return CourseMaterialUpload::where('teacher_id', $teacher->id)->where('client_upload_id', $clientUploadId)->first();
    }

    private function own(Teacher $teacher, string $uploadId): CourseMaterialUpload
    {
        return CourseMaterialUpload::where('teacher_id', $teacher->id)->find($uploadId)
            ?? throw new AppException('UPLOAD_NOT_FOUND', 404, 'Upload Not Found', 'This upload does not exist. Please start it again.');
    }

    private function materialOf(CourseMaterialUpload $upload): CourseMaterial
    {
        return CourseMaterial::find($upload->id)
            ?? throw new AppException('MATERIAL_NOT_FOUND', 404, 'Material Not Found', 'This material was uploaded and has since been deleted.');
    }

    private function beingChecked(): AppException
    {
        return new AppException('UPLOAD_BEING_CHECKED', 409, 'Still Checking', 'This file is being checked. Please wait a moment.');
    }
}
