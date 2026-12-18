<?php

namespace App\Services\SemesterTimetable;

use App\Schedular\SemesterTimetable\Grid\DayPeriodGenerator;
use App\Exceptions\AppException;
use App\Models\InstructorAvailability;
use App\Models\PeriodDuration\PeriodDuration;
use App\Models\SchoolSemester;
use App\Services\SemesterTimetable\Support\ActiveCommitments;
use App\Models\SemesterTimetable\SemesterTimetableSlot;
use App\Models\SpecialtyHall;
use App\Models\Course\CourseSpecialty;
use App\Models\Teacher\TeacherSpecialty;
use App\Models\TeacherCoursePreference;
use Carbon\Carbon;

class SemesterTimetableHelperService
{
    //teacher methods
    public function getAvailableTeachersFixed(object $currentSchool, array $params): array
    {
        $startTime = Carbon::parse($params['start_time']);
        $endTime = Carbon::parse($params['end_time']);
        $day = $params['day'];
        $schoolSemesterId = $params['school_semester_id'];

        if (!$schoolSemesterId) {
            throw new AppException(
                "missing_semester_id",
                400,
                "Semester Required",
                "School semester ID is required to check teacher availability."
            );
        }

        $schoolSemester = SchoolSemester::where("school_branch_id", $currentSchool->id)
            ->with(['schoolYear'])
            ->find($schoolSemesterId);

        if (!$schoolSemester) {
            throw new AppException(
                "school_semester_not_found",
                404,
                "Semester Not Found",
                "The specified school semester could not be found."
            );
        }

        $teachers = TeacherSpecialty::where("specialty_id", $schoolSemester->schoolYear?->specialty_id)
            ->with('teacher')
            ->get()
            ->pluck('teacher')
            ->filter()
            ->unique('id')
            ->values();

        if ($teachers->isEmpty()) {
            return [
                "recommended" => [],
                "not_recommended" => [],
                "summary" => [
                    "total_teachers" => 0,
                    "available" => 0,
                    "busy" => 0
                ]
            ];
        }

        $teacherIds = $teachers->pluck('id')->toArray();

        $busyTeacherIds = SemesterTimetableSlot::where("school_branch_id", $currentSchool->id)
            ->whereIn("teacher_id", $teacherIds)
            ->where("day_of_week", $day)
            ->where(function ($query) use ($startTime, $endTime) {
                $startTimeStr = $startTime->format('H:i:s');
                $endTimeStr = $endTime->format('H:i:s');

                $query->where(function ($q) use ($startTimeStr, $endTimeStr) {
                    $q->where('start_time', '<', $endTimeStr)
                        ->where('end_time', '>', $startTimeStr);
                });
            })
            ->whereHas('semesterTimetableVersion', fn($query) => $query->active())
            ->distinct()
            ->pluck('teacher_id')
            ->toArray();

        $recommended = [];
        $notRecommended = [];

        foreach ($teachers as $teacher) {
            $teacherData = [
                'id' => $teacher->id,
                'name' => $teacher->name,
                'profile_picture' => $teacher->profile_picture,
            ];

            if (in_array($teacher->id, $busyTeacherIds)) {
                $notRecommended[] = array_merge($teacherData, [
                    'reason' => 'Teacher is busy during the requested time slot',
                    'availability' => 'busy'
                ]);
            } else {
                $recommended[] = array_merge($teacherData, [
                    'availability' => 'available'
                ]);
            }
        }

        return [
            "recommended" => $recommended,
            "not_recommended" => $notRecommended,
            "summary" => [
                "total_teachers" => $teachers->count(),
                "available" => count($recommended),
                "busy" => count($notRecommended),
                "requested_slot" => [
                    "day" => $day,
                    "start_time" => $startTime->format('H:i:s'),
                    "end_time" => $endTime->format('H:i:s')
                ]
            ]
        ];
    }
    public function getAvailableTeachersPref(object $currentSchool, array $params): array
    {
        $startTime = Carbon::parse($params['start_time']);
        $endTime = Carbon::parse($params['end_time']);
        $day = $params['day'];
        $schoolSemesterId = $params['school_semester_id'];

        if (!$schoolSemesterId) {
            throw new AppException(
                "missing_semester_id",
                400,
                "Semester Required",
                "School semester ID is required to check teacher availability."
            );
        }

        $schoolSemester = SchoolSemester::where("school_branch_id", $currentSchool->id)
            ->with(['schoolYear'])
            ->find($schoolSemesterId);

        if (!$schoolSemester) {
            throw new AppException(
                "school_semester_not_found",
                404,
                "Semester Not Found",
                "The specified school semester could not be found."
            );
        }

        $teachers = TeacherSpecialty::where("specialty_id", $schoolSemester->schoolYear?->specialty_id)
            ->with('teacher')
            ->get()
            ->pluck('teacher')
            ->filter()
            ->unique('id')
            ->values();

        if ($teachers->isEmpty()) {
            return [
                "recommended" => [],
                "not_recommended" => [],
                "summary" => [
                    "total_teachers" => 0,
                    "available" => 0,
                    "busy" => 0
                ]
            ];
        }

        $teacherIds = $teachers->pluck('id')->toArray();

        $busyTeacherIds = SemesterTimetableSlot::where("school_branch_id", $currentSchool->id)
            ->whereIn("teacher_id", $teacherIds)
            ->where("day_of_week", $day)
            ->whereHas('semesterTimetableVersion', fn($query) => $query->active())
            // ->with(['schoolSemester', function ($query) {
            //      $query->where("end_date", '>=', now());
            // }])
            ->where(function ($query) use ($startTime, $endTime) {
                $startTimeStr = $startTime->format('H:i:s');
                $endTimeStr = $endTime->format('H:i:s');
                $query->where(function ($q) use ($startTimeStr, $endTimeStr) {
                    $q->where('start_time', '<', $endTimeStr)
                        ->where('end_time', '>', $startTimeStr);
                });
            })
            ->distinct()
            ->pluck('teacher_id')
            ->toArray();

        $instructorAvailabilities = InstructorAvailability::where("school_branch_id", $currentSchool->id)
            ->whereIn('teacher_id', $teacherIds)
            ->where('school_semester_id', $schoolSemesterId)
            ->with(['instructorAvailabilitySlot'])
            ->get()
            ->keyBy('teacher_id');

        $recommended = [];
        $notRecommended = [];

        foreach ($teachers as $teacher) {
            $teacherData = [
                'id' => $teacher->id,
                'name' => $teacher->name,
                'profile_picture' => $teacher->profile_picture,
            ];

            if (in_array($teacher->id, $busyTeacherIds)) {
                $notRecommended[] = $teacherData;
                continue;
            }

            $isAvailable = true;

            if ($instructorAvailabilities->has($teacher->id)) {
                $availability = $instructorAvailabilities->get($teacher->id);
                $availabilitySlot = $availability->instructorAvailabilitySlot;

                if ($availabilitySlot) {
                    $slotForDay = $availabilitySlot->where('day_of_week', $day)->first();

                    if (!$slotForDay) {
                        $isAvailable = false;
                    } else {
                        $slotStart = Carbon::parse($slotForDay->start_time);
                        $slotEnd = Carbon::parse($slotForDay->end_time);
                        $requestStart = Carbon::parse($startTime->format('H:i:s'));
                        $requestEnd = Carbon::parse($endTime->format('H:i:s'));

                        if ($requestStart < $slotStart || $requestEnd > $slotEnd) {
                            $isAvailable = false;
                        }
                    }
                }
            }

            if ($isAvailable) {
                $recommended[] = $teacherData;
            } else {
                $notRecommended[] = $teacherData;
            }
        }

        return [
            "recommended" => $recommended,
            "not_recommended" => $notRecommended,
            "summary" => [
                "total_teachers" => $teachers->count(),
                "available" => count($recommended),
                "busy" => count($notRecommended)
            ]
        ];
    }
    public function getTeachers(object $currentSchool, string $schoolSemesterId)
    {
        $schoolSemester = SchoolSemester::where("school_branch_id", $currentSchool->id)
            ->with(['schoolYear'])
            ->find($schoolSemesterId);

        if (!$schoolSemester) {
            throw new AppException(
                "school_semester_not_found",
                404,
                "Semester Not Found",
                "The specified school semester could not be found."
            );
        }

        $teachers = TeacherSpecialty::where("specialty_id", $schoolSemester->schoolYear?->specialty_id)
            ->with(['teacher.qualifications', 'teacher.levels', 'teacher.specialties'])
            ->get()
            ->pluck('teacher')
            ->filter()
            ->unique('id')
            ->values();

        // Load course counts for each teacher
        $teachers->each(function ($teacher) use ($currentSchool, $schoolSemester) {
            $teacher->courses_count = TeacherCoursePreference::where("school_branch_id", $currentSchool->id)
                ->where('teacher_id', $teacher->id)
                ->whereHas('course', function ($q) use ($schoolSemester) {
                    $q->where("semester_id", $schoolSemester->semester_id)
                        ->whereHas('courseSpecialties', function ($q2) use ($schoolSemester) {
                            $q2->where("specialty_id", $schoolSemester->schoolYear?->specialty_id);
                        });
                })
                ->count();
        });

        // Hours a week each teacher already teaches elsewhere (other semesters'
        // active timetables, joint courses this class does not share). The
        // weekly hours limit counts them too.
        $minutesOf = fn($period) => max(0, Carbon::parse($period['start_time'])->diffInMinutes(Carbon::parse($period['end_time']), false));
        $busyByTeacher = collect(app(ActiveCommitments::class)->busyPeriodsForGeneration(
            $currentSchool->id,
            $schoolSemester->id,
            $teachers->pluck('id')->all(),
            [],
        )['teacher_busy_periods'])->groupBy('teacher_id');
        $busyMinutes = $busyByTeacher->map(fn($periods) => $periods->sum($minutesOf));
        // The same per day, for the daily hours limit.
        $busyHoursByDay = $busyByTeacher->map(fn($periods) => $periods
            ->groupBy(fn($period) => strtolower($period['day']))
            ->map(fn($day) => round($day->sum($minutesOf) / 60, 2))
            ->all());

        // teacher_id / teacher_name / courses_count are kept for older clients;
        // the rest is what a teacher card shows.
        return $teachers->map(fn($teacher) => [
            'teacher_id' => $teacher->id,
            'teacher_name' => $teacher->name,
            'profile_picture' => $teacher->profile_picture,
            'courses_count' => $teacher->courses_count,
            'id' => $teacher->id,
            'name' => $teacher->name,
            'username' => $teacher->username ?? null,
            'qualifications' => $teacher->qualifications ?? [],
            'levels' => $teacher->levels ?? [],
            'num_assigned_courses' => $teacher->courses_count,
            'num_assigned_specialties' => $teacher->specialties?->count() ?? 0,
            'busy_hours_elsewhere' => round(($busyMinutes[$teacher->id] ?? 0) / 60, 2),
            'busy_hours_by_day' => (object) ($busyHoursByDay[$teacher->id] ?? []),
        ]);
    }

    //slots
    public function generateSlots(array $params): array
    {
        $startTime = $params['start_time'];
        $endTime = $params['end_time'];
        $day = $params['day'];
        $periodDurationId = $params['period_duration_id'];

        if (!$periodDurationId) {
            throw new AppException(
                "missing_period_duration",
                400,
                "Period Duration Required",
                "Period duration ID is required to generate time slots."
            );
        }

        $periodDuration = PeriodDuration::find($periodDurationId);

        if (!$periodDuration) {
            throw new AppException(
                "period_duration_not_found",
                404,
                "Period Duration Not Found",
                "The specified period duration could not be found."
            );
        }

        $minutes = $periodDuration->minutes;

        $start = Carbon::parse($startTime);
        $end = Carbon::parse($endTime);

        if ($start >= $end) {
            throw new AppException(
                "invalid_time_range",
                400,
                "Invalid Time Range",
                "Start time must be before end time."
            );
        }

        // Periods are laid out around the breaks, the same way as the timetable grid.
        $breaks = collect($params['breaks'] ?? [])
            ->map(fn(array $break) => [
                'start' => (int) Carbon::parse($break['start_time'])->format('G') * 60 + (int) Carbon::parse($break['start_time'])->format('i'),
                'end' => (int) Carbon::parse($break['end_time'])->format('G') * 60 + (int) Carbon::parse($break['end_time'])->format('i'),
            ])
            ->all();
        $layout = app(DayPeriodGenerator::class)->generate(
            (int) $start->format('G') * 60 + (int) $start->format('i'),
            (int) $end->format('G') * 60 + (int) $end->format('i'),
            (int) $minutes,
            $breaks,
        );

        $slots = array_map(fn(array $period) => [
            'start_time' => sprintf('%02d:%02d', intdiv($period['start'], 60), $period['start'] % 60),
            'end_time' => sprintf('%02d:%02d', intdiv($period['end'], 60), $period['end'] % 60),
            'day' => $day,
            'duration_minutes' => $minutes,
            'period_duration_id' => $periodDurationId,
            'period_duration_name' => $periodDuration->name
        ], $layout['periods']);

        if (empty($slots)) {
            throw new AppException(
                "no_slots_generated",
                422,
                "No Slots Generated",
                "Unable to generate any time slots within the provided time range."
            );
        }

        return [
            'slots' => $slots,
            'summary' => [
                'total_slots' => count($slots),
                'duration_minutes' => $minutes,
                'time_range' => [
                    'start' => $start->format('H:i'),
                    'end' => $end->format('H:i')
                ],
                'day' => $day
            ]
        ];
    }
    public function getAvailableHalls(object $currentSchool, array $params): array
    {
        $startTime = Carbon::parse($params['start_time']);
        $endTime = Carbon::parse($params['end_time']);
        $day = $params['day'];
        $schoolSemesterId = $params['school_semester_id'];

        if (!$schoolSemesterId) {
            throw new AppException(
                "missing_semester_id",
                400,
                "Semester Required",
                "School semester ID is required to check hall availability."
            );
        }

        $schoolSemester = SchoolSemester::where("school_branch_id", $currentSchool->id)
            ->with(['schoolYear'])
            ->find($schoolSemesterId);

        if (!$schoolSemester) {
            throw new AppException(
                "school_semester_not_found",
                404,
                "Semester Not Found",
                "The specified school semester could not be found."
            );
        }

        $specialtyHalls = SpecialtyHall::where('school_branch_id', $currentSchool->id)
            ->where("specialty_id", $schoolSemester->schoolYear?->specialty_id)
            ->with(['hall'])
            ->get()
            ->pluck('hall')
            ->filter()
            ->unique('id')
            ->values();

        if ($specialtyHalls->isEmpty()) {
            return [
                "recommended" => [],
                "not_recommended" => [],
                "summary" => [
                    "total_halls" => 0,
                    "available" => 0,
                    "busy" => 0
                ]
            ];
        }

        $hallIds = $specialtyHalls->pluck('id')->toArray();
        $startTimeStr = $startTime->format('H:i:s');
        $endTimeStr = $endTime->format('H:i:s');

        $busyHallIds = SemesterTimetableSlot::where("school_branch_id", $currentSchool->id)
            ->whereIn("hall_id", $hallIds)
            ->where("day_of_week", $day)
            ->where(function ($query) use ($startTimeStr, $endTimeStr) {
                $query->where(function ($q) use ($startTimeStr, $endTimeStr) {
                    $q->where('start_time', '<', $endTimeStr)
                        ->where('end_time', '>', $startTimeStr);
                });
            })
            ->whereHas('semesterTimetableVersion', fn($query) => $query->active())
            ->distinct()
            ->pluck('hall_id')
            ->toArray();

        $recommended = [];
        $notRecommended = [];

        foreach ($specialtyHalls as $hall) {
            $hallData = [
                'id' => $hall->id,
                'name' => $hall->name,
                'capacity' => $hall->capacity,
                'location' => $hall->location ?? null,
            ];

            if (in_array($hall->id, $busyHallIds)) {
                $notRecommended[] = $hallData;
            } else {
                $recommended[] = $hallData;
            }
        }

        return [
            "recommended" => $recommended,
            "not_recommended" => $notRecommended,
            "summary" => [
                "total_halls" => $specialtyHalls->count(),
                "available" => count($recommended),
                "busy" => count($notRecommended),
                "requested_slot" => [
                    "day" => $day,
                    "start_time" => $startTime->format('H:i:s'),
                    "end_time" => $endTime->format('H:i:s')
                ]
            ]
        ];
    }
    public function getCourses(object $currentSchool, array $params)
    {
        $schoolSemesterId = $params['school_semester_id'] ?? null;
        $teacherId = $params['teacher_id'] ?? null;

        $schoolSemester = SchoolSemester::where("school_branch_id", $currentSchool->id)
            ->find($schoolSemesterId);

        if (!$schoolSemester) {
            throw new AppException(
                "missing_school_semester",
                400,
                "School Semester Required",
                "School Semester Not Found is required to generate time slots."
            );
        }

        if ($teacherId) {
            $courses = TeacherCoursePreference::where("school_branch_id", $currentSchool->id)
                ->where('teacher_id', $teacherId)
                ->whereHas('course', function ($q) use ($schoolSemester) {
                    $q->where("semester_id", $schoolSemester->semester_id)
                        ->whereHas('courseSpecialties', function ($query) use ($schoolSemester) {
                            $query->where("specialty_id", $schoolSemester->schoolYear?->specialty_id);
                        });
                })
                ->with(['course.types', 'course.teacherCoursePreference.teacher'])
                ->get()
                ->pluck('course');

            return $this->courseCards($courses);
        }

        $courses = CourseSpecialty::where("school_branch_id", $currentSchool->id)
            ->where("specialty_id", $schoolSemester->schoolYear?->specialty_id)
            ->whereHas('course', function ($q) use ($schoolSemester) {
                $q->where("semester_id", $schoolSemester->semester_id);
            })
            ->with(['course.types', 'course.teacherCoursePreference.teacher'])
            ->get()
            ->pluck('course');

        return $this->courseCards($courses);
    }

    /**
     * Courses with what a course card shows: credit, whether a teacher is
     * assigned, and who teaches it.
     */
    private function courseCards($courses)
    {
        return collect($courses)
            ->filter()
            ->unique('id')
            ->map(function ($course) {
                $teachers = $course->teacherCoursePreference
                    ->pluck('teacher')
                    ->filter()
                    ->unique('id')
                    ->map(fn($teacher) => [
                        'id' => $teacher->id,
                        'name' => $teacher->name,
                        'first_name' => $teacher->first_name,
                        'username' => $teacher->username ?? null,
                        'profile_picture' => $teacher->profile_picture ?? null,
                    ])
                    ->values()
                    ->all();

                return [
                    ...collect($course->toArray())->except('teacher_course_preference')->all(),
                    'course_credit' => $course->credit,
                    'assignment_status' => $teachers ? 'assigned' : 'unassigned',
                    'teachers' => $teachers,
                ];
            })
            ->values();
    }

    /**
     * Halls assigned to the semester's specialty, with what a hall card shows.
     * `usable` says whether generation can place lessons there (available and
     * with a hall type), and `unusable_reason` why not.
     */
    public function getHalls(object $currentSchool, string $schoolSemesterId)
    {
        $schoolSemester = SchoolSemester::where("school_branch_id", $currentSchool->id)
            ->with(['schoolYear'])
            ->find($schoolSemesterId);

        if (!$schoolSemester) {
            throw new AppException(
                "school_semester_not_found",
                404,
                "Semester Not Found",
                "The specified school semester could not be found."
            );
        }

        return SpecialtyHall::where("school_branch_id", $currentSchool->id)
            ->where("specialty_id", $schoolSemester->schoolYear?->specialty_id)
            ->with(['hall.types'])
            ->get()
            ->pluck('hall')
            ->filter()
            ->unique('id')
            ->map(function ($hall) {
                $reason = match (true) {
                    $hall->status !== 'available' => 'This hall is marked unavailable.',
                    $hall->types->isEmpty() => 'This hall has no hall type.',
                    default => null,
                };

                return [
                    'id' => $hall->id,
                    'name' => $hall->name,
                    'capacity' => $hall->capacity,
                    'location' => $hall->location,
                    'status' => $hall->status,
                    'types' => $hall->types->map(fn($type) => ['id' => $type->id, 'name' => $type->name])->values()->all(),
                    'usable' => $reason === null,
                    'unusable_reason' => $reason,
                ];
            })
            ->sortBy([['usable', 'desc'], ['name', 'asc']])
            ->values();
    }
}
