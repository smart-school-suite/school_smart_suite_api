<?php

namespace App\Services\Notification;

use App\Models\Announcement;
use App\Models\Announcement\AnnouncementRecipient;
use App\Models\Exam\Exam;
use App\Models\Exam\ExamCandidate;
use App\Models\FeeSchedule;
use App\Models\Graduation\GraduationRecord;
use App\Models\Promotion\StudentPromotionRecord;
use App\Models\ResitCandidates;
use App\Models\ResitExam;
use App\Models\SchoolEvent\SchoolEvent;
use App\Models\SchoolEvent\SchoolEventInvitee;
use App\Models\SchoolSemester;
use App\Models\Specialty;
use App\Models\Studentresit;
use App\Notifications\Student\AnnouncementPublished;
use App\Notifications\Student\ExamResultsPublished;
use App\Notifications\Student\ExamTimetablePublished;
use App\Notifications\Student\FeeSchedulePublished;
use App\Notifications\Student\Graduated;
use App\Notifications\Student\PromotionDecided;
use App\Notifications\Student\ResitResultsPublished;
use App\Notifications\Student\ResitTimetablePublished;
use App\Notifications\Student\SchoolEventPublished;
use App\Notifications\Student\SemesterTimetablePublished;
use App\Models\AdditionalFees;
use App\Models\AdditionalFeeTransactions;
use App\Models\RegistrationFeeTransactions;
use App\Models\ResitFeeTransactions;
use App\Models\Student;
use App\Models\TuitionFeeTransactions;
use App\Notifications\Student\AdditionalFeeCharged;
use App\Notifications\Student\AdditionalFeePaymentReceived;
use App\Notifications\Student\AdditionalFeeUpdated;
use App\Notifications\Student\Formats;
use App\Notifications\Student\PaymentReversed;
use App\Notifications\Student\RegistrationFeePaymentReceived;
use App\Notifications\Student\ResitFeePaymentReceived;
use App\Notifications\Student\StudentNotification;
use App\Notifications\Student\TuitionFeePaymentReceived;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * The one place that tells students about what happens to them: payments,
 * charges, timetables, results, promotion, graduation.
 *
 * Call it inside or after the transaction that made the change: the
 * notifications are queued after commit, so nothing is sent for a change
 * that rolls back. It never throws: a notification that cannot be built
 * is logged and the business action goes on.
 */
class StudentNotifier
{
    // ---------------------------------------------------------- payments

    public function tuitionPaymentReceived(TuitionFeeTransactions $transaction): void
    {
        $this->guard(__FUNCTION__, function () use ($transaction) {
            $tuition = $transaction->tuition()->first();
            if (! $tuition) {
                return;
            }
            $branch = $transaction->school_branch_id;
            $balance = $tuition->amount_left;

            $this->send($tuition->student_id, $branch, new TuitionFeePaymentReceived(
                (string) $tuition->id,
                Formats::money($transaction->amount, $branch),
                Formats::money($balance, $branch),
                $balance <= 0,
                $transaction->transaction_id,
            ));
        });
    }

    public function tuitionPaymentReversed(TuitionFeeTransactions $transaction): void
    {
        $this->guard(__FUNCTION__, function () use ($transaction) {
            $studentId = $transaction->tuition()->value('student_id');
            $this->reversed($studentId, $transaction->school_branch_id, 'tuition_fee', 'your tuition', $transaction->amount, $transaction->transaction_id);
        });
    }

    public function additionalFeePaymentReceived(AdditionalFeeTransactions $transaction): void
    {
        $this->guard(__FUNCTION__, function () use ($transaction) {
            $fee = AdditionalFees::with('feeCategory')->find($transaction->fee_id);
            if (! $fee) {
                return;
            }
            $this->send($fee->student_id, $fee->school_branch_id, new AdditionalFeePaymentReceived(
                (string) $fee->id,
                $this->feeLabel($fee),
                Formats::money($transaction->amount, $fee->school_branch_id),
                $transaction->transaction_id,
            ));
        });
    }

    public function additionalFeePaymentReversed(AdditionalFeeTransactions $transaction): void
    {
        $this->guard(__FUNCTION__, function () use ($transaction) {
            $fee = AdditionalFees::with('feeCategory')->find($transaction->fee_id);
            if (! $fee) {
                return;
            }
            $this->reversed($fee->student_id, $fee->school_branch_id, 'additional_fee', $this->feeLabel($fee), $transaction->amount, $transaction->transaction_id);
        });
    }

    public function registrationFeePaymentReceived(RegistrationFeeTransactions $transaction): void
    {
        $this->guard(__FUNCTION__, function () use ($transaction) {
            $fee = $transaction->registrationFee()->with('specialty.level')->first();
            if (! $fee) {
                return;
            }
            $this->send($fee->student_id, $fee->school_branch_id, new RegistrationFeePaymentReceived(
                (string) $fee->id,
                Formats::money($transaction->amount, $fee->school_branch_id),
                $fee->specialty?->level?->name,
                $transaction->transaction_id,
            ));
        });
    }

    public function registrationFeePaymentReversed(RegistrationFeeTransactions $transaction): void
    {
        $this->guard(__FUNCTION__, function () use ($transaction) {
            $fee = $transaction->registrationFee()->first();
            if (! $fee) {
                return;
            }
            $this->reversed($fee->student_id, $fee->school_branch_id, 'registration_fee', 'your registration fee', $transaction->amount, $transaction->transaction_id);
        });
    }

    public function resitPaymentReceived(ResitFeeTransactions $transaction): void
    {
        $this->guard(__FUNCTION__, function () use ($transaction) {
            $resit = $transaction->studentResit()->withTrashed()->with('courses')->first();
            if (! $resit) {
                return;
            }
            $this->send($resit->student_id, $resit->school_branch_id, new ResitFeePaymentReceived(
                (string) $resit->id,
                $this->courseLabel($resit->courses),
                Formats::money($transaction->amount, $resit->school_branch_id),
                $transaction->transaction_id,
            ));
        });
    }

    public function resitPaymentReversed(ResitFeeTransactions $transaction): void
    {
        $this->guard(__FUNCTION__, function () use ($transaction) {
            $resit = $transaction->studentResit()->withTrashed()->with('courses')->first();
            if (! $resit) {
                return;
            }
            $this->reversed($resit->student_id, $resit->school_branch_id, 'resit_fee', 'the resit of ' . $this->courseLabel($resit->courses), $transaction->amount, $transaction->transaction_id);
        });
    }

    // ----------------------------------------------------------- charges

    public function additionalFeeCharged(AdditionalFees $fee): void
    {
        $this->guard(__FUNCTION__, function () use ($fee) {
            $fee->loadMissing('feeCategory');
            $this->send($fee->student_id, $fee->school_branch_id, new AdditionalFeeCharged(
                (string) $fee->id,
                $this->feeLabel($fee),
                (string) $fee->reason,
                Formats::money($fee->amount, $fee->school_branch_id),
                Formats::date($fee->due_date),
            ));
        });
    }

    /** @param iterable<string> $feeIds */
    public function additionalFeesCharged(iterable $feeIds): void
    {
        $this->guard(__FUNCTION__, function () use ($feeIds) {
            AdditionalFees::with('feeCategory')->whereIn('id', collect($feeIds)->all())->get()
                ->each(fn (AdditionalFees $fee) => $this->additionalFeeCharged($fee));
        });
    }

    public function additionalFeeUpdated(AdditionalFees $fee): void
    {
        $this->guard(__FUNCTION__, function () use ($fee) {
            $fee->loadMissing('feeCategory');
            $this->send($fee->student_id, $fee->school_branch_id, new AdditionalFeeUpdated(
                (string) $fee->id,
                $this->feeLabel($fee),
                Formats::money($fee->amount, $fee->school_branch_id),
                Formats::date($fee->due_date),
            ));
        });
    }

    // ------------------------------------------------- schedules and exams

    public function feeSchedulePublished(FeeSchedule $schedule, bool $updated = false): void
    {
        $this->guard(__FUNCTION__, function () use ($schedule, $updated) {
            $schedule->loadMissing(['schoolYear.systemAcademicYear']);
            $slots = $schedule->feeScheduleSlot()->orderBy('due_date')->get();
            if ($slots->isEmpty()) {
                return;
            }
            $this->send(
                $this->specialtyStudents($schedule->schoolYear?->specialty_id, $schedule->school_branch_id),
                $schedule->school_branch_id,
                new FeeSchedulePublished(
                    (string) $schedule->id,
                    $schedule->schoolYear?->systemAcademicYear?->name,
                    $slots->count(),
                    Formats::date($slots->first()->due_date),
                    $updated,
                ),
            );
        });
    }

    public function examTimetablePublished(string $examId, bool $updated = false): void
    {
        $this->guard(__FUNCTION__, function () use ($examId, $updated) {
            $exam = Exam::with('examType')->find($examId);
            if (! $exam) {
                return;
            }
            $this->send(
                ExamCandidate::where('exam_id', $exam->id)->pluck('student_id'),
                $exam->school_branch_id,
                new ExamTimetablePublished((string) $exam->id, Formats::examName($exam->examType), Formats::date($exam->start_date), $updated),
            );
        });
    }

    public function resitTimetablePublished(string $resitExamId, bool $updated = false): void
    {
        $this->guard(__FUNCTION__, function () use ($resitExamId, $updated) {
            $exam = ResitExam::with('examType')->find($resitExamId);
            if (! $exam) {
                return;
            }
            $this->send(
                ResitCandidates::where('resit_exam_id', $exam->id)->pluck('student_id'),
                $exam->school_branch_id,
                new ResitTimetablePublished((string) $exam->id, Formats::examName($exam->examType, 'resit'), Formats::date($exam->start_date), $updated),
            );
        });
    }

    public function semesterTimetablePublished(string $schoolSemesterId, bool $updated = false): void
    {
        $this->guard(__FUNCTION__, function () use ($schoolSemesterId, $updated) {
            $semester = SchoolSemester::with(['semester', 'schoolYear'])->find($schoolSemesterId);
            if (! $semester) {
                return;
            }
            $this->send(
                $this->specialtyStudents($semester->schoolYear?->specialty_id, $semester->school_branch_id),
                $semester->school_branch_id,
                new SemesterTimetablePublished((string) $semester->id, $semester->semester?->name, $updated),
            );
        });
    }

    /** One notification per candidate: each is told how many courses they resit. */
    public function examResultsPublished(string $examId): void
    {
        $this->guard(__FUNCTION__, function () use ($examId) {
            $exam = Exam::with('examType')->find($examId);
            if (! $exam) {
                return;
            }
            $name = Formats::examName($exam->examType);
            $resits = Studentresit::where('exam_id', $exam->id)
                ->selectRaw('student_id, COUNT(*) as total')
                ->groupBy('student_id')
                ->pluck('total', 'student_id');

            // Only candidates with a complete result: the others are told when
            // their last mark is entered (examResultReady).
            ExamCandidate::where('exam_id', $exam->id)->evaluated()->pluck('student_id')->unique()->chunk(500)
                ->each(function ($ids) use ($exam, $name, $resits) {
                    $this->recipients($ids, $exam->school_branch_id)->each(
                        fn (Student $student) => $this->send($student, $exam->school_branch_id, new ExamResultsPublished(
                            (string) $exam->id,
                            $name,
                            (int) ($resits[$student->id] ?? 0),
                        ))
                    );
                });
        });
    }

    /**
     * A candidate evaluated after the exam's results were released (the
     * school publishes before every candidate is evaluated): their result is
     * there now.
     */
    public function examResultReady(ExamCandidate $candidate): void
    {
        $this->guard(__FUNCTION__, function () use ($candidate) {
            $exam = Exam::with('examType')->find($candidate->exam_id);
            if (! $exam) {
                return;
            }
            $resits = Studentresit::where('exam_id', $exam->id)->where('student_id', $candidate->student_id)->count();
            $this->send($candidate->student_id, $exam->school_branch_id, new ExamResultsPublished(
                (string) $exam->id,
                Formats::examName($exam->examType),
                $resits,
            ));
        });
    }

    public function resitResultsPublished(string $resitExamId): void
    {
        $this->guard(__FUNCTION__, function () use ($resitExamId) {
            $exam = ResitExam::with('examType')->find($resitExamId);
            if (! $exam) {
                return;
            }
            // Only candidates with their resit scores in: the others are told
            // when their scores are entered (resitResultReady).
            $this->send(
                ResitCandidates::where('resit_exam_id', $exam->id)->whereHas('resitScores')->pluck('student_id'),
                $exam->school_branch_id,
                new ResitResultsPublished((string) $exam->id, Formats::examName($exam->examType, 'resit')),
            );
        });
    }

    /**
     * A resit candidate evaluated after the resit results were released (the
     * school publishes before every candidate is evaluated): their result is
     * there now.
     */
    public function resitResultReady(ResitCandidates $candidate): void
    {
        $this->guard(__FUNCTION__, function () use ($candidate) {
            $exam = ResitExam::with('examType')->find($candidate->resit_exam_id);
            if (! $exam) {
                return;
            }
            $this->send(
                $candidate->student_id,
                $exam->school_branch_id,
                new ResitResultsPublished((string) $exam->id, Formats::examName($exam->examType, 'resit')),
            );
        });
    }

    // ------------------------------------------------- promotion, graduation

    public function promotionDecided(StudentPromotionRecord $record): void
    {
        $this->guard(__FUNCTION__, function () use ($record) {
            if (! in_array($record->outcome, ['promoted', 'repeated'], true)) {
                return;
            }
            $level = Specialty::with('level')->find($record->to_specialty_id)?->level?->name;
            $this->send($record->student_id, $record->school_branch_id, new PromotionDecided($record->outcome === 'promoted', $level));
        });
    }

    public function graduated(GraduationRecord $record): void
    {
        $this->guard(__FUNCTION__, function () use ($record) {
            $specialty = Specialty::find($record->specialty_id)?->specialty_name;
            $this->send($record->student_id, $record->school_branch_id, new Graduated($specialty));
        });
    }

    // --------------------------------------------- announcements and events

    public function announcementPublished(Announcement $announcement): void
    {
        $this->guard(__FUNCTION__, function () use ($announcement) {
            $this->send(
                AnnouncementRecipient::where('announcement_id', $announcement->id)
                    ->where('recipient_type', (new Student())->getMorphClass())
                    ->pluck('recipient_id'),
                $announcement->school_branch_id,
                new AnnouncementPublished(
                    (string) $announcement->id,
                    trim((string) $announcement->title) ?: 'New announcement',
                    Formats::excerpt($announcement->content),
                ),
            );
        });
    }

    public function schoolEventPublished(SchoolEvent $event): void
    {
        $this->guard(__FUNCTION__, function () use ($event) {
            $this->send(
                SchoolEventInvitee::where('event_id', $event->id)
                    ->where('actorable_type', (new Student())->getMorphClass())
                    ->pluck('actorable_id'),
                $event->school_branch_id,
                new SchoolEventPublished(
                    (string) $event->id,
                    trim((string) $event->title) ?: 'School event',
                    Formats::date($event->start_date),
                    trim((string) $event->location) ?: null,
                ),
            );
        });
    }

    // ----------------------------------------------------------- sending

    /**
     * Send one notification to students of a branch.
     *
     * @param string|iterable<string>|Student|Collection $students ids or models
     */
    public function send(mixed $students, ?string $schoolBranchId, StudentNotification $notification): void
    {
        $this->guard(class_basename($notification), function () use ($students, $schoolBranchId, $notification) {
            $recipients = $this->recipients($students, $schoolBranchId);
            if ($recipients->isNotEmpty()) {
                Notification::send($recipients, $notification);
            }
        });
    }

    /** Students of a branch, from ids or models (other branches' are dropped). */
    private function recipients(mixed $students, ?string $schoolBranchId): Collection
    {
        if ($students instanceof Student) {
            $students = [$students];
        }
        $students = collect(is_iterable($students) ? $students : [$students])->filter();

        $models = $students->filter(fn ($s) => $s instanceof Student);
        $ids = $students->reject(fn ($s) => $s instanceof Student)->map(fn ($id) => (string) $id)->unique();

        if ($ids->isNotEmpty()) {
            $ids->chunk(500)->each(function ($chunk) use (&$models, $schoolBranchId) {
                $models = $models->merge(
                    Student::query()
                        ->when($schoolBranchId, fn ($q) => $q->inBranch($schoolBranchId))
                        ->whereIn('students.id', $chunk->values()->all())
                        ->get()
                );
            });
        }

        // Students passed in may have been loaded without their branch: load their current enrolments at once.
        (new \Illuminate\Database\Eloquent\Collection($models->filter(fn (Student $s) => ! array_key_exists('school_branch_id', $s->getAttributes()))->all()))
            ->loadMissing('currentEnrollment');

        // Only students enrolled in the branch now: one who left gets no more of its news.
        return $models
            ->filter(fn (Student $s) => ! $schoolBranchId || $s->school_branch_id === $schoolBranchId)
            ->unique('id')
            ->values();
    }

    /** Students of a specialty who have not dropped out. */
    private function specialtyStudents(?string $specialtyId, ?string $branchId): Collection
    {
        if (! $specialtyId) {
            return collect();
        }
        return Student::query()
            ->when($branchId, fn ($q) => $q->inBranch($branchId))
            ->where('specialty_id', $specialtyId)
            ->where('dropout_status', false)
            ->get();
    }

    private function reversed(?string $studentId, ?string $branchId, string $kind, string $label, mixed $amount, ?string $reference): void
    {
        if (! $studentId) {
            return;
        }
        $this->send($studentId, $branchId, new PaymentReversed($kind, $label, Formats::money($amount, $branchId), $reference));
    }

    private function feeLabel(AdditionalFees $fee): string
    {
        $name = trim((string) ($fee->feeCategory?->title ?? ''));
        return $name !== '' ? $name : (trim((string) $fee->reason) ?: 'an additional fee');
    }

    private function courseLabel(mixed $course): string
    {
        $title = trim((string) ($course?->course_title ?? ''));
        $code = trim((string) ($course?->course_code ?? ''));
        if ($title === '') {
            return 'your course';
        }
        return $code !== '' ? "{$title} ({$code})" : $title;
    }

    /** Runs $work; logs and swallows anything it throws. */
    protected function guard(string $what, callable $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            Log::warning('Student notification not sent', [
                'notification' => $what,
                'error' => $e::class . ': ' . $e->getMessage(),
            ]);
        }
    }
}
