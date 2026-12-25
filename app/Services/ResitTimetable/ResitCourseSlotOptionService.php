<?php

namespace App\Services\ResitTimetable;

use App\Exceptions\AppException;
use App\Models\ResitExam;
use App\Services\ExamTimetable\ExamCourseSlotOptionService;
use App\Services\ResitTimetable\Support\ResitSchedulerInput;

/**
 * The times a resit can be requested at, checked as resit generation places
 * them: the exam timetable's check, run on the resit exam's scheduler input,
 * so each course counts only its own candidates and keeps clear of the other
 * active exam and resit timetables.
 */
class ResitCourseSlotOptionService
{
    public function __construct(
        private ResitSchedulerInput $input,
        private ExamCourseSlotOptionService $options,
    ) {}

    /**
     * @param array $params the constraint payload, plus course_ids and dates
     */
    public function options(object $currentSchool, string $resitExamId, array $params): array
    {
        $resitExam = ResitExam::where('school_branch_id', $currentSchool->id)
            ->with(['schoolYear'])
            ->find($resitExamId);

        if (!$resitExam) {
            throw new AppException('Resit exam not found', 404, 'Resit Exam Not Found', 'The resit exam does not exist or was deleted.');
        }

        return $this->options->fromPayload($this->input->build($currentSchool->id, $resitExam, $params), $params);
    }
}
