<?php

namespace App\Services\SemesterTimetable;

use App\Models\SemesterTimetable\SemesterTimetable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The request a timetable version was generated from, as stored with it in
 * MongoDB (semester_timetable.request_payload).
 */
class TimetableRequestPayload
{
    public function forVersion(string $schoolBranchId, string $versionId): ?array
    {
        try {
            $timetable = SemesterTimetable::where('school_branch_id', $schoolBranchId)
                ->where('timetable_version_id', $versionId)
                ->orderBy('created_at', 'desc')
                ->first();
        } catch (Throwable $e) {
            // The timetable still shows without it; only the school day is lost.
            Log::warning('Timetable request payload unavailable', ['version_id' => $versionId, 'error' => $e->getMessage()]);
            return null;
        }

        $payload = json_decode(json_encode($timetable?->request_payload ?? null), true);

        return is_array($payload) ? $payload : null;
    }
}
