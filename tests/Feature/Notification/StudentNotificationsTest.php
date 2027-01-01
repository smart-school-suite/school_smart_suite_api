<?php

namespace Tests\Feature\Notification;

use App\Events\Actions\AdminActionEvent;
use App\Events\Actions\StudentActionEvent;
use App\Exceptions\AppException;
use App\Models\Student;
use App\Models\Teacher;
use App\Notifications\ActivationCode\Student\StudentSubscribedNotification;
use App\Notifications\ActivationCode\Student\StudentSubscriptionRenewalReminderNotification;
use App\Notifications\ElectionWinner;
use Illuminate\Notifications\Events\NotificationSent;
use App\Models\TuitionFeeTransactions;
use App\Notifications\CandidacyRejected;
use App\Notifications\Student\Formats;
use App\Notifications\Student\StudentNotification;
use App\Notifications\Student\TuitionFeePaymentReceived;
use App\Services\AdditionalFee\AdditionalFeePaymentService;
use App\Services\AdditionalFee\AdditionalFeeService;
use App\Services\Exam\ExamResultService;
use App\Services\Notification\StudentNotifier;
use App\Services\TuitionFee\TuitionFeePaymentService;
use App\Services\TuitionFee\TuitionFeeTransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Concerns\SeedsNotificationUsers;
use Tests\TestCase;

/**
 * What students are told when something concerns them: the message reads
 * well, reaches the right students only, and is sent only once the change
 * is committed.
 */
class StudentNotificationsTest extends TestCase
{
    use RefreshDatabase, SeedsNotificationUsers;

    private object $school;
    private object $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([AdminActionEvent::class, StudentActionEvent::class]);
        Bus::fake([\App\Jobs\NotificationJobs\SendAdminTuitionFeePaidNotificationJob::class]);
        $this->seedNotificationUsers();
        Formats::forget();
        $this->school = (object) ['id' => 'branch-1'];
        $this->admin = (object) ['id' => 'adm-1'];

        DB::table('countries')->insert(['id' => 'cm', 'country' => 'Cameroon', 'code' => 'CM', 'currency' => 'XAF', 'official_language' => 'en']);
        DB::table('schools')->insert(['id' => 'school-1', 'name' => 'Test School', 'type' => 'private', 'country_id' => 'cm']);
        DB::table('specialties')->insert(['id' => 's', 'specialty_name' => 'Software Engineering', 'registration_fee' => 0, 'school_fee' => 150000, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'd', 'level_id' => 'lvl-1']);
        DB::table('tuition_fees')->insert(['id' => 'fee-1', 'student_id' => 'stu-1', 'school_branch_id' => 'branch-1', 'specialty_id' => 's', 'tution_fee_total' => 150000]);
    }

    /** @return array<int, array> the data of a student's notifications, oldest first */
    private function inbox(string $studentId = 'stu-1'): array
    {
        return DB::table('notifications')->where('notifiable_id', $studentId)->orderBy('created_at')->pluck('data')
            ->map(fn ($data) => json_decode($data, true))->all();
    }

    private function payTuition(float $amount): void
    {
        app(TuitionFeePaymentService::class)->payStudentFees(
            ['tuition_id' => 'fee-1', 'amount' => $amount, 'payment_method' => 'cash'],
            $this->school,
            $this->admin,
        );
    }

    // ------------------------------------------------------------ payments

    public function test_a_tuition_payment_tells_the_student_what_was_paid_and_what_is_left(): void
    {
        $this->device(Student::find('stu-1'), 'token-1');

        $this->payTuition(50000);

        $inbox = $this->inbox();
        $this->assertCount(1, $inbox);
        $reference = TuitionFeeTransactions::sole()->transaction_id;
        $this->assertSame([
            'type' => 'tuition_fee_payment_received',
            'title' => 'Tuition payment received',
            'body' => "We received your payment of **XAF 50,000** (ref. {$reference}) towards your tuition. Remaining balance: **XAF 100,000**.",
            'route' => '/setting/finances/Transaction',
            'tuition_id' => 'fee-1',
            // The app opens this payment's receipt with it.
            'transaction_reference' => $reference,
        ], $inbox[0]);

        $push = $this->push->sent[0]['message'];
        $this->assertSame('Tuition payment received', $push->title);
        // The phone opens the receipt from the push too.
        $this->assertSame($reference, $push->data['transaction_reference']);
        $this->assertStringNotContainsString('**', $push->body);
        $this->assertSame('fees', $push->data['category']);
        $this->assertArrayNotHasKey('body', $push->data, 'amounts stay out of the push data');
        $this->assertSame([], $this->inbox('stu-2'), 'nobody else is told');
    }

    public function test_the_last_payment_says_the_tuition_is_fully_paid(): void
    {
        $this->payTuition(100000);
        $this->payTuition(50000);

        $last = $this->inbox()[1];
        $this->assertSame('Tuition fully paid', $last['title']);
        $this->assertStringContainsString('is now **fully paid**', $last['body']);
    }

    public function test_a_refused_payment_sends_nothing(): void
    {
        try {
            $this->payTuition(999999);
            $this->fail('The overpayment was accepted.');
        } catch (AppException) {
        }

        $this->assertSame([], $this->inbox());
    }

    public function test_nothing_is_sent_for_a_change_that_rolls_back(): void
    {
        try {
            DB::transaction(function () {
                Student::find('stu-1')->notify(new TuitionFeePaymentReceived('fee-1', 'XAF 1', 'XAF 0', true));
                throw new \RuntimeException('rolled back');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame([], $this->inbox());
    }

    public function test_a_reversed_payment_is_explained(): void
    {
        $this->payTuition(50000);
        $transaction = TuitionFeeTransactions::sole();

        app(TuitionFeeTransactionService::class)->reverseFeePaymentTransaction($transaction->id, $this->school, $this->admin);

        $last = $this->inbox()[1];
        $this->assertSame('tuition_fee_payment_reversed', $last['type']);
        $this->assertSame('Payment reversed: your tuition', $last['title']);
        $this->assertStringContainsString("Your payment of **XAF 50,000** for your tuition (ref. {$transaction->transaction_id}) was reversed", $last['body']);
    }

    public function test_an_additional_fee_charge_and_its_payment(): void
    {
        DB::table('additional_fee_categories')->insert(['id' => 'cat-1', 'title' => 'Library', 'status' => 'active', 'school_branch_id' => 'branch-1']);

        $fee = app(AdditionalFeeService::class)->createStudentAdditionalFees(
            ['student_id' => 'stu-1', 'reason' => 'Lost book', 'amount' => 2500, 'additionalfee_category_id' => 'cat-1', 'due_date' => '2027-01-15'],
            $this->school,
            $this->admin,
        );
        app(AdditionalFeePaymentService::class)->payAdditionalFees(
            ['fee_id' => $fee->id, 'amount' => 2500, 'payment_method' => 'cash'],
            $this->school,
            $this->admin,
        );

        [$charged, $paid] = $this->inbox();
        $this->assertSame('additional_fee_charged', $charged['type']);
        $this->assertSame('New fee: Library', $charged['title']);
        $this->assertSame('You have been charged **XAF 2,500** for Library (Lost book). Please pay by **15 Jan 2027**.', $charged['body']);
        $this->assertSame('additional_fee_payment_received', $paid['type']);
        $this->assertStringStartsWith('We received your payment of **XAF 2,500** for Library', $paid['body']);
    }

    // -------------------------------------------------------------- results

    private function seedExam(): void
    {
        DB::table('exam_types')->insert(['id' => 'type-1', 'exam_name' => 'First Semester Exam', 'semester_id' => 'sem', 'semester' => 'first', 'type' => 'exam', 'program_name' => 'p']);
        DB::table('exams')->insert(['id' => 'exam-1', 'school_branch_id' => 'branch-1', 'exam_type_id' => 'type-1', 'start_date' => '2027-01-10', 'school_year_id' => 'year-1']);
        // Both candidates are evaluated (a mark in, none pending), so the results can be published.
        foreach (['stu-1', 'stu-2'] as $student) {
            $candidate = (string) Str::uuid();
            DB::table('exam_candidates')->insert(['id' => $candidate, 'exam_id' => 'exam-1', 'student_id' => $student, 'school_branch_id' => 'branch-1']);
            DB::table('exam_scores')->insert(['id' => Str::uuid(), 'score' => 50, 'school_branch_id' => 'branch-1', 'candidate_id' => $candidate, 'course_id' => 'course-a', 'exam_id' => 'exam-1', 'grade_id' => 'grade-1']);
        }
        foreach (['course-a', 'course-b'] as $course) {
            DB::table('student_resits')->insert(['id' => Str::uuid(), 'student_id' => 'stu-2', 'exam_id' => 'exam-1', 'course_id' => $course, 'school_branch_id' => 'branch-1', 'fee' => 5000]);
        }
    }

    public function test_published_results_reach_each_candidate_once_with_their_resits(): void
    {
        $this->seedExam();
        $publish = fn () => app(ExamResultService::class)->publishExamResult($this->school, Student::find('stu-1'), ['exam_id' => 'exam-1', 'status' => 'publish']);

        $publish();
        $publish();
        $this->artisan('notifications:send-due')->assertSuccessful();

        $this->assertCount(1, $this->inbox('stu-1'));
        $this->assertSame('First Semester Exam results are out', $this->inbox('stu-1')[0]['title']);
        $this->assertSame('Your results for **First Semester Exam** are now available.', $this->inbox('stu-1')[0]['body']);
        $this->assertSame('/exam/exam-result/exam-1', $this->inbox('stu-1')[0]['route']);
        $this->assertStringContainsString('You have **2 courses** to resit', $this->inbox('stu-2')[0]['body']);
        $this->assertSame([], $this->inbox('stu-other'));
    }

    public function test_scheduled_results_are_announced_when_their_time_comes(): void
    {
        $this->seedExam();
        app(ExamResultService::class)->publishExamResult($this->school, Student::find('stu-1'), [
            'exam_id' => 'exam-1', 'status' => 'scheduled', 'published_at' => now()->addHour()->toDateTimeString(),
        ]);
        $this->assertSame([], $this->inbox(), 'not before the time');

        $this->travel(61)->minutes();
        $this->artisan('notifications:send-due')->assertSuccessful();
        $this->artisan('notifications:send-due')->assertSuccessful();

        $this->assertCount(1, $this->inbox());
        $this->assertSame('exam_results_available', $this->inbox()[0]['type']);
    }

    public function test_results_published_long_ago_are_not_announced(): void
    {
        $this->seedExam();
        DB::table('exam_result_publications')->insert(['id' => Str::uuid(), 'exam_id' => 'exam-1', 'school_branch_id' => 'branch-1', 'published_at' => now()->subDays(30)]);

        $this->artisan('notifications:send-due')->assertSuccessful();

        $this->assertSame([], $this->inbox());
    }

    // ---------------------------------------------------- timetables, others

    public function test_a_semester_timetable_reaches_the_specialty_students_who_are_still_enrolled(): void
    {
        DB::table('students')->where('id', 'stu-2')->update(['dropout_status' => true]);
        DB::table('semesters')->insert(['id' => 'sem', 'name' => 'First Semester', 'count' => 1, 'program_name' => 'p']);
        DB::table('school_semesters')->insert(['id' => 'ss-1', 'semester_id' => 'sem', 'school_year_id' => 'year-1', 'school_branch_id' => 'branch-1', 'start_date' => '2026-10-01', 'end_date' => '2027-02-01']);
        DB::table('school_academic_years')->insert(['id' => 'year-1', 'specialty_id' => 's', 'system_academic_year_id' => 'sys-1', 'school_branch_id' => 'branch-1', 'start_date' => '2026-09-01', 'end_date' => '2027-07-01']);

        app(StudentNotifier::class)->semesterTimetablePublished('ss-1');

        $this->assertSame([
            'type' => 'timetable_available',
            'title' => 'Class timetable is out',
            'body' => 'Your class timetable for the **First Semester** is now available.',
            'route' => '/Schedule',
            'school_semester_id' => 'ss-1',
        ], $this->inbox()[0]);
        $this->assertSame([], $this->inbox('stu-2'), 'dropped out');
        $this->assertSame([], $this->inbox('stu-other'), 'other branch');
    }

    public function test_an_announcement_reaches_only_its_student_recipients_once(): void
    {
        DB::table('announcements')->insert([
            'id' => 'ann-1', 'title' => 'Campus closed Friday', 'status' => 'active', 'published_at' => now()->subMinute(),
            'content' => '<p>The campus will be <strong>closed</strong> on Friday for maintenance.</p>', 'school_branch_id' => 'branch-1', 'label_id' => 'label-1',
        ]);
        foreach ([['stu-1', Student::class], ['tea-1', \App\Models\Teacher::class]] as [$id, $class]) {
            DB::table('announcement_recipients')->insert(['id' => Str::uuid(), 'announcement_id' => 'ann-1', 'recipient_id' => $id, 'recipient_type' => (new $class())->getMorphClass(), 'school_branch_id' => 'branch-1']);
        }

        $this->artisan('notifications:send-due')->assertSuccessful();
        $this->artisan('notifications:send-due')->assertSuccessful();

        $this->assertCount(1, $this->inbox());
        $this->assertSame('Campus closed Friday', $this->inbox()[0]['title']);
        $this->assertSame('The campus will be closed on Friday for maintenance.', $this->inbox()[0]['body']);
        $this->assertSame([], $this->inbox('stu-2'));
        $this->assertNotNull(DB::table('announcements')->value('notification_sent_at'));
    }

    public function test_a_rejected_candidacy_gives_the_reason(): void
    {
        $data = (new CandidacyRejected('Class Delegate', 'Student Council 2027', 'el-1', 'Your GPA is below the minimum.'))->toArray(Student::find('stu-1'));

        $this->assertSame('candidacy_rejected', $data['type']);
        $this->assertSame('Your application to run for **Class Delegate** in Student Council 2027 was not approved. Reason given: Your GPA is below the minimum.', $data['body']);
        $this->assertSame('el-1', $data['election_id']);
    }

    // ------------------------------------------------------------- channels

    /** @return array<int, string> the channels notifications went out on, for one notifiable */
    private function channelsSentTo(object $notifiable, callable $send): array
    {
        $channels = [];
        Event::listen(NotificationSent::class, function (NotificationSent $e) use ($notifiable, &$channels) {
            if ($e->notifiable->is($notifiable)) {
                $channels[] = $e->channel;
            }
        });
        $send();
        sort($channels);
        return $channels;
    }

    public function test_students_get_notifications_in_the_app_live_and_by_push_never_by_email(): void
    {
        $student = Student::find('stu-1');
        $this->device($student, 'token-1');

        $channels = $this->channelsSentTo($student, fn () => $this->payTuition(50000));

        $this->assertSame(['broadcast', 'database'], $channels, 'in-app list and Ably; no mail');
        $this->assertCount(1, $this->push->sent, 'and a push');
    }

    public function test_the_ably_message_carries_the_same_type_as_the_in_app_list(): void
    {
        $notification = new TuitionFeePaymentReceived('tuition-1', '50,000 FCFA', '0 FCFA', true, 'TXN-1');
        $event = new \Illuminate\Notifications\Events\BroadcastNotificationCreated(
            Student::find('stu-1'), $notification, $notification->toArray(Student::find('stu-1')),
        );

        $payload = $event->broadcastWith();
        $this->assertSame('tuition_fee_payment_received', $payload['type']);
        $this->assertSame('Tuition fully paid', $payload['title']);
        $this->assertSame('private-App.Models.Student.stu-1', $event->broadcastOn()[0]->name);
    }

    public function test_no_notification_class_can_email_a_student(): void
    {
        $student = Student::find('stu-1');

        // A class that still lists mail in via(), like the older ones did.
        $legacy = new class extends \Illuminate\Notifications\Notification {
            public function via($n) { return ['mail', 'database']; }
            public function toMail($n) { return (new \Illuminate\Notifications\Messages\MailMessage())->line('x'); }
            public function toArray($n) { return ['title' => 'Legacy', 'body' => 'x']; }
        };
        $channels = $this->channelsSentTo($student, fn () => $student->notify($legacy));

        $this->assertNotContains('mail', $channels);
        $this->assertContains('database', $channels, 'the in-app copy still goes out');
    }

    public function test_election_notifications_still_email_staff_but_not_students(): void
    {
        $teacher = Teacher::find('tea-1');
        $student = Student::find('stu-1');

        $toTeacher = $this->channelsSentTo($teacher, fn () => $teacher->notify(new ElectionWinner('Staff Rep', 'Staff Council', 'el-1')));
        $toStudent = $this->channelsSentTo($student, fn () => $student->notify(new ElectionWinner('Class Delegate', 'Student Council', 'el-2')));

        $this->assertContains('mail', $toTeacher);
        $this->assertSame(['broadcast', 'database'], $toStudent);
    }

    public function test_subscription_notifications_are_in_app_with_a_type_and_push_category(): void
    {
        $student = Student::find('stu-1');

        $channels = $this->channelsSentTo($student, function () use ($student) {
            $student->notify(new StudentSubscribedNotification('2027-09-30'));
            $student->notify(new StudentSubscriptionRenewalReminderNotification(daysRemaining: 7, expiryDate: '2027-09-30'));
        });

        $this->assertSame(['broadcast', 'broadcast', 'database', 'database'], $channels);
        [$activated, $reminder] = $this->inbox();
        $this->assertSame('subscription_activated', $activated['type']);
        $this->assertSame('Your subscription is active until **30 Sep 2027**. You now have access to every feature of the app.', $activated['body']);
        $this->assertSame('Your subscription ends in 7 days', $reminder['title']);
        $this->assertSame('account', config('push.types.subscription_activated'));
        $this->assertSame('account', config('push.types.subscription_renewal_reminder'));
    }

    public function test_the_notifier_never_breaks_the_action_it_reports(): void
    {
        $orphan = new TuitionFeeTransactions(['amount' => 10, 'transaction_id' => 'T', 'tuition_id' => 'missing', 'school_branch_id' => 'branch-1']);

        app(StudentNotifier::class)->tuitionPaymentReceived($orphan);
        app(StudentNotifier::class)->examResultsPublished('no-such-exam');

        $this->assertSame([], $this->inbox());
    }

    public function test_every_student_notification_type_has_a_push_category(): void
    {
        $types = config('push.types');
        foreach (glob(app_path('Notifications/Student/*.php')) as $file) {
            $class = 'App\\Notifications\\Student\\' . basename($file, '.php');
            if (! is_subclass_of($class, StudentNotification::class) || (new \ReflectionClass($class))->isAbstract()) {
                continue;
            }
            foreach ($this->typesOf($class) as $type) {
                $this->assertArrayHasKey($type, $types, "{$class} sends '{$type}', which config/push.php does not map");
            }
        }
        foreach (['election_application_open', 'election_voting_open', 'election_results_published', 'election_winner', 'candidacy_approved', 'candidacy_rejected'] as $type) {
            $this->assertSame('elections', $types[$type]);
        }
    }

    /** The types a notification class can send (each variant built with dummy values). */
    private function typesOf(string $class): array
    {
        $params = (new \ReflectionClass($class))->getConstructor()->getParameters();
        $variants = [];
        foreach ([false, true] as $flag) {
            $args = array_map(function (\ReflectionParameter $p) use ($flag) {
                return match ($p->getType()?->getName()) {
                    'bool' => $flag,
                    'int' => 1,
                    default => $p->getName() === 'kind' ? 'tuition_fee' : 'x',
                };
            }, $params);
            $variants[] = (new $class(...$args))->type();
        }
        return array_unique($variants);
    }
}
