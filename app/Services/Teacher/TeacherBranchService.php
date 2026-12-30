<?php

namespace App\Services\Teacher;

use App\Exceptions\AppException;
use App\Models\ExamTimetable\ExamInvigilator;
use App\Models\ExamTimetable\ExamSessionInvigilator;
use App\Models\ResitTimetable\ResitInvigilator;
use App\Models\ResitTimetable\ResitSessionInvigilator;
use App\Models\Schoolbranches;
use App\Models\Teacher;
use App\Models\Teacher\TeacherSchoolBranch;
use App\Models\Teacher\TeacherSpecialty;
use App\Models\TeacherCoursePreference;
use App\Notifications\AdminActivity\AdminActivity;
use App\Notifications\AdminActivity\Messages\TeacherActivity;
use App\Services\Notification\AdminActivityNotifier;
use App\Services\Notification\TeacherNotifier;
use App\Support\Deletion\DeletionChecks;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which branches a teacher works in: adding them to a branch, taking them out
 * of one, moving them, and finding the teacher someone means.
 *
 * The teacher (their name, sign-in and contact details) is one record shared
 * by every branch. Leaving a branch ends the membership and never deletes the
 * teacher or what they did there.
 */
class TeacherBranchService
{
    /**
     * Teachers of the school's other branches who could be added to this one.
     * Teachers of other institutions are never listed: those are added by the
     * email and phone number they give (see findExisting()).
     */
    public function assignable(object $currentSchool, ?string $search = null): Collection
    {
        $siblings = $this->schoolBranches($currentSchool)->reject(fn(string $name, string $id) => $id === $currentSchool->id);

        return Teacher::whereHas('memberships', fn($query) => $query->current()->whereIn('school_branch_id', $siblings->keys()))
            ->whereDoesntHave('memberships', fn($query) => $query->current()->where('school_branch_id', $currentSchool->id))
            ->when($search, fn($query) => $query->where(fn($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")))
            ->with($this->summaryRelations($siblings))
            ->orderBy('name')
            ->limit(50)
            ->get()
            ->map(fn(Teacher $teacher) => $this->summary($teacher, $siblings));
    }

    /**
     * Whether these details belong to someone who already has an account, so an
     * admin knows before filling in the rest of the form:
     *
     * - in_branch: they already work in this branch
     * - existing: confirmed as the same person, and can be added
     * - unconfirmed: the email is taken, but not certainly by this person
     * - new: nobody has this email; `name_taken` when the branch already has
     *   a teacher with this name, which registration refuses
     */
    public function lookup(object $currentSchool, string $email, ?string $phone, ?string $name = null): array
    {
        $email = trim($email);
        $here = Teacher::inBranch($currentSchool->id)->whereIn('email', array_unique([$email, mb_strtolower($email)]))->first();
        if ($here) {
            return ['status' => 'in_branch', 'teacher' => ['id' => $here->id, 'name' => $here->name]];
        }

        try {
            $teacher = $this->findExisting($currentSchool, $email, $phone, $name);
        } catch (AppException) {
            return ['status' => 'unconfirmed', 'teacher' => null];
        }
        if (!$teacher) {
            return [
                'status' => 'new',
                'teacher' => null,
                'name_taken' => $name !== null && Teacher::inBranch($currentSchool->id)->where('name', trim($name))->exists(),
            ];
        }

        $branches = $this->schoolBranches($currentSchool);
        $sameSchool = $teacher->memberships->pluck('school_branch_id')->intersect($branches->keys())->isNotEmpty();
        if ($sameSchool) {
            $teacher->load($this->summaryRelations($branches));

            return ['status' => 'existing', 'same_school' => true, 'teacher' => $this->summary($teacher, $branches)];
        }

        // Someone of another institution: only who they are, never where they work.
        return ['status' => 'existing', 'same_school' => false, 'teacher' => $teacher->only(['name', 'first_name', 'last_name', 'email', 'phone'])];
    }

    /**
     * Where a teacher of this branch works and worked within the same school,
     * and which of the school's branches they could move to. Branches of other
     * institutions are private to those and are not mentioned.
     */
    public function branchesOf(object $currentSchool, string $teacherId): array
    {
        $teacher = $this->teacherInBranch($currentSchool, $teacherId);
        $branches = $this->schoolBranches($currentSchool);
        $memberships = $teacher->memberships()->whereIn('school_branch_id', $branches->keys())->get();
        $current = $memberships->whereNull('left_at');

        return [
            'teacher' => ['id' => $teacher->id, 'name' => $teacher->name],
            'branches' => $memberships
                ->sortBy(fn(TeacherSchoolBranch $membership) => [
                    $membership->school_branch_id === $currentSchool->id ? 0 : 1,
                    $membership->left_at ? 1 : 0,
                    $branches[$membership->school_branch_id],
                ])
                ->map(fn(TeacherSchoolBranch $membership) => [
                    'school_branch_id' => $membership->school_branch_id,
                    'name' => $branches[$membership->school_branch_id],
                    'is_current_branch' => $membership->school_branch_id === $currentSchool->id,
                    'status' => $membership->left_at ? 'left' : $membership->status,
                    'joined_at' => $membership->joined_at?->toDateString(),
                    'left_at' => $membership->left_at?->toDateString(),
                    'history' => $membership->history ?? [],
                ])
                ->values(),
            'transfer_branches' => $branches
                ->except($current->pluck('school_branch_id')->all())
                ->map(fn(string $name, string $id) => ['id' => $id, 'name' => $name])
                ->values(),
        ];
    }

    /**
     * The one existing teacher these details certainly belong to, or null when
     * the email is new. The email decides, never a name on its own:
     *
     * - in the same school, the email plus the same name or phone number;
     * - elsewhere, the email plus the same phone number, because the other
     *   institution's records can't be shown to check against.
     *
     * Anything less certain is refused rather than guessed.
     *
     * @throws AppException when the email is taken but the person can't be confirmed
     */
    public function findExisting(object $currentSchool, string $email, ?string $phone, ?string $name = null): ?Teacher
    {
        $email = trim($email);
        $candidates = Teacher::whereIn('email', array_unique([$email, mb_strtolower($email)]))
            ->with('memberships:id,teacher_id,school_branch_id,left_at')
            ->lockForUpdate()
            ->get();
        if ($candidates->isEmpty()) {
            return null;
        }

        $branchIds = $this->schoolBranches($currentSchool)->keys();
        [$ours, $others] = $candidates->partition(
            fn(Teacher $teacher) => $teacher->memberships->pluck('school_branch_id')->intersect($branchIds)->isNotEmpty()
        );
        $samePhone = fn(Teacher $teacher) => self::samePhone($teacher->phone, $phone);
        $sameName = fn(Teacher $teacher) => $name !== null && self::nameKey($teacher->name) === self::nameKey($name);

        $matches = $ours->filter(fn(Teacher $teacher) => $samePhone($teacher) || $sameName($teacher));
        if ($matches->isEmpty()) {
            $matches = $others->filter($samePhone);
        }
        if ($matches->count() === 1) {
            return $matches->first();
        }

        throw new AppException(
            'The email belongs to an existing teacher who could not be confirmed as the same person.',
            409,
            'Email Already Registered',
            $matches->count() > 1
                ? "Several teacher accounts use '{$email}', so we can't tell which one you mean. Ask support to correct them, or use another email."
                : "'{$email}' is already the email of a teacher account. If this is the same person, enter the phone number on their account to add them to this branch. Otherwise use another email."
        );
    }

    /**
     * Adds an existing teacher to the branch: one of the school's own, chosen
     * by id, or anyone by the email and phone number of their account.
     */
    public function addExisting(object $currentSchool, array $data, ?object $authAdmin): Teacher
    {
        $teacher = DB::transaction(function () use ($currentSchool, $data) {
            $teacher = empty($data['teacher_id'])
                ? $this->findExisting($currentSchool, $data['email'], $data['phone'] ?? null)
                : Teacher::whereHas('memberships', fn($query) => $query->whereIn('school_branch_id', $this->schoolBranches($currentSchool)->keys()))
                    ->find($data['teacher_id']);

            if (!$teacher) {
                throw new AppException(
                    'Teacher not found',
                    404,
                    'Teacher Not Found',
                    'No teacher account matches these details. Check them, or register the teacher as a new one.'
                );
            }

            $this->join($teacher, $currentSchool, $data + ['qualifications' => $this->qualificationsIn(
                $teacher,
                $this->schoolBranches($currentSchool)->keys()->all()
            )]);
            app(TeacherNotifier::class)->joinedBranch($teacher->id, $currentSchool->id);

            return $teacher;
        });

        AdminActivityNotifier::notify(TeacherActivity::created($teacher->id, $teacher->name), $currentSchool, $authAdmin);

        return $this->teacherInBranch($currentSchool, $teacher->id);
    }

    /**
     * Starts (or restarts) the teacher's membership of the branch, with the
     * levels and qualifications the branch records for them. Call inside a
     * transaction.
     */
    public function join(Teacher $teacher, object $branch, array $data = []): TeacherSchoolBranch
    {
        Teacher::whereKey($teacher->id)->lockForUpdate()->first();
        $membership = TeacherSchoolBranch::where('teacher_id', $teacher->id)
            ->where('school_branch_id', $branch->id)
            ->lockForUpdate()
            ->first();

        if ($membership && !$membership->left_at) {
            throw new AppException(
                'The teacher already works in this branch.',
                409,
                'Already In This Branch',
                "{$teacher->name} already works in this school branch."
            );
        }

        $membership ??= new TeacherSchoolBranch(['teacher_id' => $teacher->id, 'school_branch_id' => $branch->id]);
        // The previous period is already in `history` (see end()).
        $membership->fill(['status' => $data['status'] ?? 'active', 'joined_at' => now(), 'left_at' => null])->save();
        $this->saveBranchDetails($teacher, $branch->id, $data);

        return $membership;
    }

    /** Replaces the levels and qualifications the branch records for the teacher, when they are given. */
    public function saveBranchDetails(Teacher $teacher, string $branchId, array $data): void
    {
        // withPivotValue limits what sync() removes to this branch's rows, and sets the branch on new ones.
        if (array_key_exists('allowed_level_ids', $data)) {
            $teacher->levels()->withPivotValue('school_branch_id', $branchId)->sync(
                collect($data['allowed_level_ids'])->filter()->unique()->values()->all()
            );
        }

        if (array_key_exists('qualifications', $data)) {
            $teacher->qualifications()->withPivotValue('school_branch_id', $branchId)->sync(
                collect($data['qualifications'])->filter(fn($item) => !empty($item['qualification_id']))
                    ->mapWithKeys(fn($item) => [$item['qualification_id'] => [
                        'field_of_study' => $item['field_of_study'] ?? null,
                        'year' => $item['year'] ?? null,
                        'institution' => $item['institution'] ?? null,
                    ]])
                    ->all()
            );
        }
    }

    /** Takes the teacher out of the branch. Their account and past timetables, exams and records stay. */
    public function remove(object $currentSchool, string $teacherId): Teacher
    {
        return DB::transaction(function () use ($currentSchool, $teacherId) {
            Teacher::whereKey($teacherId)->lockForUpdate()->first();
            $teacher = $this->teacherInBranch($currentSchool, $teacherId);
            $this->end($teacher, $currentSchool->id, 'removed');
            app(TeacherNotifier::class)->leftBranch($teacher->id, $currentSchool->id);

            return $teacher;
        });
    }

    /** Moves the teacher to another branch of the same school, taking their levels and qualifications along. */
    public function transfer(object $currentSchool, string $teacherId, string $targetBranchId, ?object $authAdmin): array
    {
        $target = Schoolbranches::where('school_id', $currentSchool->school_id)->find($targetBranchId);
        if (!$target || $target->id === $currentSchool->id) {
            throw new AppException(
                'Invalid transfer branch',
                422,
                'Choose Another Branch',
                'A teacher can only be transferred to another branch of the same school.'
            );
        }

        $teacher = DB::transaction(function () use ($currentSchool, $teacherId, $target) {
            Teacher::whereKey($teacherId)->lockForUpdate()->first();
            $teacher = $this->teacherInBranch($currentSchool, $teacherId);
            $details = [
                'status' => $teacher->status,
                'allowed_level_ids' => $teacher->levels()->wherePivot('school_branch_id', $currentSchool->id)->pluck('levels.id')->all(),
                'qualifications' => $this->qualificationsIn($teacher, [$currentSchool->id]),
            ];

            $this->end($teacher, $currentSchool->id, 'transferred', $target);
            $this->join($teacher, $target, $details);
            app(TeacherNotifier::class)->transferred($teacher->id, $currentSchool->id, $target->id);

            return $teacher;
        });

        $name = AdminActivity::personName($teacher);
        AdminActivityNotifier::notify(TeacherActivity::deleted($teacher->id, $name), $currentSchool, $authAdmin);
        AdminActivityNotifier::notify(TeacherActivity::created($teacher->id, $name), $target, $authAdmin);

        return [
            'teacher' => ['id' => $teacher->id, 'name' => $teacher->name],
            'from' => ['id' => $currentSchool->id, 'name' => $currentSchool->name],
            'to' => ['id' => $target->id, 'name' => $target->name],
        ];
    }

    public function setStatus(object $currentSchool, string $teacherId, string $status): Teacher
    {
        $teacher = $this->teacherInBranch($currentSchool, $teacherId);
        TeacherSchoolBranch::where('teacher_id', $teacher->id)
            ->where('school_branch_id', $currentSchool->id)
            ->update(['status' => $status]);
        if ($teacher->status !== $status) {
            app(TeacherNotifier::class)->branchStatusChanged($teacher->id, $currentSchool->id, active: $status === 'active');
        }

        return $this->teacherInBranch($currentSchool, $teacherId);
    }

    /** Whether another institution also relies on this teacher's name and contact details. */
    public function sharedWithAnotherInstitution(object $currentSchool, Teacher $teacher): bool
    {
        return $teacher->memberships()
            ->current()
            ->whereNotIn('school_branch_id', $this->schoolBranches($currentSchool)->keys())
            ->exists();
    }

    /**
     * Ends the membership. Refused while the branch still counts on the
     * teacher. What they were assigned to is written to the history and then
     * unassigned, so nothing is planned with them any more; everything that
     * happened stays where it is.
     */
    private function end(Teacher $teacher, string $branchId, string $reason, ?Schoolbranches $movedTo = null): void
    {
        DeletionChecks::teacherInBranch($teacher, $branchId);

        $courses = TeacherCoursePreference::where('school_branch_id', $branchId)->where('teacher_id', $teacher->id);
        $specialties = TeacherSpecialty::where('school_branch_id', $branchId)->where('teacher_id', $teacher->id);
        $membership = TeacherSchoolBranch::where('teacher_id', $teacher->id)
            ->where('school_branch_id', $branchId)
            ->lockForUpdate()
            ->firstOrFail();
        $leftAt = now();

        $membership->history = [...($membership->history ?? []), [
            'joined_at' => $membership->joined_at?->toDateString(),
            'left_at' => $leftAt->toDateString(),
            'reason' => $reason,
            'moved_to' => $movedTo?->name,
            'courses' => (clone $courses)->with('course:id,course_code,course_title')->get()->pluck('course')->filter()
                ->map(fn($course) => ['id' => $course->id, 'code' => $course->course_code, 'title' => $course->course_title])->values()->all(),
            'specialties' => (clone $specialties)->with('specialty.level')->get()->pluck('specialty')->filter()
                ->map(fn($specialty) => ['id' => $specialty->id, 'name' => $specialty->specialty_name, 'level' => $specialty->level?->name])->values()->all(),
        ]];
        $membership->left_at = $leftAt;
        $membership->save();

        $courses->delete();
        $specialties->delete();
        // Exams they were put forward for but got no session in; sessions they supervised stay.
        foreach ([ExamInvigilator::class => ExamSessionInvigilator::class, ResitInvigilator::class => ResitSessionInvigilator::class] as $invigilator => $session) {
            $invigilator::where('school_branch_id', $branchId)
                ->where('actorable_type', Teacher::class)
                ->where('actorable_id', $teacher->id)
                ->whereNotIn('id', $session::query()->select('invigilator_id'))
                ->delete();
        }
    }

    /** The qualifications these branches recorded for the teacher, in the shape saveBranchDetails() takes. */
    private function qualificationsIn(Teacher $teacher, array $branchIds): array
    {
        return $teacher->qualifications()->wherePivotIn('school_branch_id', $branchIds)->get()
            ->map(fn($qualification) => [
                'qualification_id' => $qualification->id,
                ...$qualification->pivot->only(['field_of_study', 'year', 'institution']),
            ])
            ->all();
    }

    /** What summary() needs, limited to these branches (id => name). */
    private function summaryRelations(Collection $branches): array
    {
        return [
            'currentAvatar',
            'memberships' => fn($query) => $query->current()->whereIn('school_branch_id', $branches->keys()),
            'levels' => fn($query) => $query->wherePivotIn('school_branch_id', $branches->keys()->all()),
            'qualifications' => fn($query) => $query->wherePivotIn('school_branch_id', $branches->keys()->all()),
        ];
    }

    /** A teacher of the school as shown when choosing who to add. */
    private function summary(Teacher $teacher, Collection $branches): array
    {
        return [
            'id' => $teacher->id,
            'name' => $teacher->name,
            'first_name' => $teacher->first_name,
            'last_name' => $teacher->last_name,
            'email' => $teacher->email,
            'phone' => $teacher->phone,
            'profile_picture' => $teacher->currentAvatar?->object_key,
            'branches' => $teacher->memberships
                ->map(fn(TeacherSchoolBranch $membership) => ['id' => $membership->school_branch_id, 'name' => $branches[$membership->school_branch_id]])
                ->values(),
            // What the school's branches recorded, to start from in the new branch.
            'levels' => $teacher->levels->unique('id')->sortBy('level')->map->only(['id', 'name'])->values(),
            'qualifications' => $teacher->qualifications->unique('id')
                ->map(fn($item) => ['id' => $item->id, 'name' => $item->name, 'abbreviation' => $item->abbreviation, 'field_of_study' => $item->pivot->field_of_study])
                ->values(),
        ];
    }

    private function teacherInBranch(object $currentSchool, string $teacherId): Teacher
    {
        return Teacher::inBranch($currentSchool->id)->findOrFail($teacherId);
    }

    /** @return Collection<string, string> id => name of every branch of the same school, this one included */
    private function schoolBranches(object $currentSchool): Collection
    {
        $schoolId = $currentSchool->school_id ?? Schoolbranches::whereKey($currentSchool->id)->value('school_id');

        return Schoolbranches::where('school_id', $schoolId)->orderBy('name')->pluck('name', 'id');
    }

    /** Compares the national part of two phone numbers, so "+237 677 00 00 01" and "677000001" are the same. */
    public static function samePhone(?string $a, ?string $b): bool
    {
        $a = preg_replace('/\D/', '', (string) $a);
        $b = preg_replace('/\D/', '', (string) $b);

        return min(strlen($a), strlen($b)) >= 8 && (str_ends_with($a, $b) || str_ends_with($b, $a));
    }

    private static function nameKey(?string $name): string
    {
        return mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $name)));
    }
}
