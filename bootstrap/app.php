<?php

use App\Exceptions\AppException;
use App\Exceptions\AuthException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Http\Middleware\IdentifyTenant;
use App\Http\Middleware\SchoolAdminAccountControl\CheckSchoolAdminAccountStatus;
use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;
use App\Services\ApiResponseService;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        channels: __DIR__ . '/../routes/channels.php',
        health: '/up',
        then: function () {
            Route::prefix('api/v1/auth/student')
                ->group(base_path('routes/Auth/Student.php'));

            Route::prefix('api/v1/auth/school-admin')
                ->group(base_path('routes/Auth/SchoolAdmin.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/school-admin')
                ->group(base_path('routes/Notification/SchoolAdminNotification.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/teacher')
                ->group(base_path('routes/Notification/TeacherNotification.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/student')
                ->group(base_path('routes/Notification/StudentNotification.php'));

            Route::prefix('api/v1/auth/teacher')
                ->group(base_path('routes/Auth/Teacher.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class,])->prefix('api/v1/teacher')
                ->group(base_path('routes/Teacher/Teacher.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/pdf')
                ->group(base_path('routes/PDF/Pdf.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/school-branch-setting')
                ->group(base_path('routes/Setting/SchoolBranchSetting.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class, CheckSchoolAdminAccountStatus::class])->prefix('api/v1/resit-candidate')
                ->group(base_path('routes/Exam/ResitExamCandidate.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/school-admin')
                ->group(base_path('routes/SchoolAdmin/SchoolAdmin.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/student')
                ->group(base_path('routes/Student/Student.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class, CheckSchoolAdminAccountStatus::class])->prefix('api/v1/student-transfer')
                ->group(base_path('routes/Student/StudentTransfer.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/role')
                ->group(base_path('routes/RoleAndPermission/Role.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/hall')
                ->group(base_path("routes/Hall/Hall.php"));

            Route::middleware(['auth:sanctum'])->prefix('api/v1/hall-type')
                ->group(base_path('routes/Hall/HallType.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/specialty-hall')
                ->group(base_path('routes/Hall/SpecialtyHall.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/permission')
                ->group(base_path('routes/RoleAndPermission/Permission.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/registration-fees')
                ->group(base_path("routes/Fee/RegistrationFee.php"));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/resit-payment')
                ->group(base_path("routes/Resit/ResitPayment.php"));

            Route::prefix('api/v1/school-branch')
                ->group(base_path('routes/School/SchoolBranch.php'));

            Route::prefix('api/v1/school')
                ->group(base_path('routes/School/School.php'));

            Route::prefix('api/v1/country')
                ->group(base_path('routes/Country/Country.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/school-asset')
              ->group(base_path('routes/Asset/Asset.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class,])->prefix('api/v1/department')
                ->group(base_path('routes/Department/Department.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class,])->prefix('api/v1/specialty')
                ->group(base_path('routes/Specialty/Specialty.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class,])->prefix('api/v1/course')
                ->group(base_path('routes/Course/Course.php'));
            Route::middleware(['auth:sanctum'])->prefix('api/v1/course-type')
                ->group(base_path('routes/Course/CourseType.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/parent')
                ->group(base_path('routes/Parent/Parent.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class, CheckSchoolAdminAccountStatus::class])->prefix('api/v1/exam-score')
                ->group(base_path('routes/Exam/ExamScore.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class, CheckSchoolAdminAccountStatus::class])->prefix('api/v1/resit-evaluation')
                ->group(base_path('routes/Resit/ResitEvaluation.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class, CheckSchoolAdminAccountStatus::class])->prefix('api/v1/resit-evaluation-helper')
                ->group(base_path('routes/Resit/ResitEvaluationHelper.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class, CheckSchoolAdminAccountStatus::class])->prefix('api/v1/resit-score')
                ->group(base_path('routes/Resit/ResitScore.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/semester-joint-course')
                ->group(base_path('routes/JointCourse/SemesterJointCourse.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/audience')
                ->group(base_path('routes/Audience/Audience.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/teacher-avialability')
                ->group(base_path('routes/Teacher/TeacherAvialability.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/level')
                ->group(base_path('routes/Level/Level.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/level-type')
                ->group(base_path('routes/Level/LevelType.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/student-promotion-record')
                ->group(base_path('routes/Promotion/StudentPromotionRecord.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/promotion-run')
                ->group(base_path('routes/Promotion/PromotionRun.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/graduation-batch')
                ->group(base_path('routes/Graduation/GraduationBatch.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/graduation-record')
                ->group(base_path('routes/Graduation/GraduationRecord.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/alumni')
                ->group(base_path('routes/Graduation/Alumni.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/grade')
                ->group(base_path('routes/Grade/Grade.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/grade-scale')
                ->group(base_path('routes/Grade/GradeScale.php'));

            Route::middleware(['auth:sanctum'])->prefix('api/v1/grade-category')
                ->group(base_path('routes/Grade/GradeCategory.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/exam')
                ->group(base_path('routes/Exam/Exam.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/exam-timetable')
                ->group(base_path('routes/Exam/ExamTimetable.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/school-semester')
                ->group(base_path('routes/Semester/SchoolSemester.php'));

            Route::middleware(['auth:sanctum'])->prefix('api/v1/semester')
                ->group(base_path('routes/Semester/Semester.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/election-role')
                ->group(base_path("routes/Election/ElectionRole.php"));
            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/election-candidate')
                ->group(base_path('routes/Election/ElectionCandidate.php'));
            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/election-type')
                ->group(base_path('routes/Election/ElectionType.php'));
            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/election')
                ->group(base_path('routes/Election/Election.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/election-application')
                ->group(base_path("routes/Election/ElectionApplication.php"));
            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/election-office')
                ->group(base_path('routes/Election/ElectionOffice.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/fee-schedule')
                ->group(base_path('routes/Fee/FeePaymentSchedule.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/fee-waiver')
                ->group(base_path("routes/Fee/FeeWaiver.php"));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/additional-fees')
                ->group(base_path("routes/Fee/AdditionalFee.php"));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/student-batch')
                ->group(base_path("routes/Student/StudentBatch.php"));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/additional-fee-category')
                ->group(base_path("routes/Fee/AdditionalFeeCategory.php"));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/tuition-fee')
                ->group(base_path('routes/Fee/FeePayment.php'));

            Route::middleware(['auth:sanctum'])->prefix('api/v1/letter-grade')
                ->group(base_path("routes/Grade/LetterGrade.php"));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/exam-type')
                ->group(base_path("routes/Exam/ExamType.php"));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/expenses-category')
                ->group(base_path("routes/SchoolExpenses/SchoolExpensesCategory.php"));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/school-expenses')
                ->group(base_path("routes/SchoolExpenses/SchoolExpenses.php"));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/resit-timetable')
                ->group(base_path("routes/Resit/ResitTimetable.php"));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/resit-timetable-generation')
                ->group(base_path('routes/Resit/ResitTimetableGeneration.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/resit-joint-course-timetable')
                ->group(base_path('routes/ResitJointCourse/ResitJointCourseTimetable.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/student-resit')
                ->group(base_path("routes/Resit/StudentResit.php"));

            Route::middleware(['auth:sanctum', IdentifyTenant::class, CheckSchoolAdminAccountStatus::class])->prefix('api/v1/exam-candidate')
                ->group(base_path("routes/Exam/ExamCandidates.php"));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/activation-code-transaction')
                ->group(base_path("routes/ActivationCode/ActivationCodeTransaction.php"));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/exam-results')
                ->group(base_path("routes/Exam/ExamResults.php"));

            Route::middleware(['auth:sanctum', IdentifyTenant::class, CheckSchoolAdminAccountStatus::class])->prefix('api/v1/resit-results')
                ->group(base_path("routes/Resit/ResitResults.php"));

            Route::middleware(['auth:sanctum'])->prefix('api/v1/student-parent-relationship')
                ->group(base_path("routes/Student/StudentParentRelationship.php"));

            Route::prefix('api/v1/app-admin')
                ->group(base_path("routes/AppAdmin/AppAdmin.php"));

            Route::prefix('api/v1/auth/app-admin')
                ->group(base_path("routes/Auth/AppAdmin.php"));

            Route::prefix('api/v1/subscription-payment')
                ->group(base_path("routes/Subscription/SubscriptionPayment.php"));

            Route::prefix('api/v1/school-subscription')
                ->group(base_path("routes/Subscription/SchoolSubscription.php"));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/school-event')
                ->group(base_path("routes/Event/SchoolEvent.php"));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/student-promotion')
                ->group(base_path("routes/Student/StudentPromotion.php"));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/teacher-specialty')
                ->group(base_path("routes/Teacher/TeacherSpecialty.php"));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/academic-stats')
                ->group(base_path('routes/Stats/AcademicStats.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/financial-stats')
                ->group(base_path('routes/Stats/FinancialStats.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/operational-stats')
                ->group(base_path('routes/Stats/OperationalStats.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/resit-exam')
                ->group(base_path("routes/Exam/ResitExam.php"));

            Route::middleware(['auth:sanctum'])->prefix('api/v1/announcement-label')
                ->group(base_path('routes/Annnouncement/AnnouncementLabel.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/announcement-tag')
                ->group(base_path('routes/Annnouncement/AnnouncementTag.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/announcement-category')
                ->group(base_path('routes/Annnouncement/AnnouncementCategory.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/announcement')
                ->group(base_path('routes/Annnouncement/Announcement.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/event-category')
                ->group(base_path('routes/Event/SchoolEventCategory.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/event-tag')
                ->group(base_path('routes/Event/SchoolEventTag.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/teacher-course')
                ->group(base_path('routes/Course/TeacherCoursePreference.php'));

            Route::middleware(['auth:sanctum'])->prefix('api/v1/fee-installment')
                ->group(base_path('routes/FeeInstallment/FeeInstallment.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/feature')
                ->group(base_path('routes/SubscriptionPlan/Feature.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/feature-plan')
                ->group(base_path('routes/SubscriptionPlan/FeaturePlan.php'));

            Route::prefix('api/v1/plan')
                ->group(base_path('routes/SubscriptionPlan/Plan.php'));

            Route::prefix('api/v1/payment-method-category')
                ->group(base_path('routes/PaymentMethod/PaymentMethodCategory.php'));

            Route::prefix('api/v1/payment-method')
                ->group(base_path('routes/PaymentMethod/PaymentMethod.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/activation-code')
                ->group(base_path('routes/ActivationCode/ActivationCode.php'));

            Route::middleware(['auth:sanctum'])->prefix('api/v1/activation-code-type')
                ->group(base_path('routes/ActivationCode/ActivationCodeType.php'));

            Route::middleware(['auth:sanctum'])->prefix('api/v1/student-source')
                ->group(base_path('routes/Student/StudentSource.php'));

            Route::middleware(['auth:sanctum'])->prefix('api/v1/gender')
                ->group(base_path('routes/Gender/Gender.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/school-academic-year')
                ->group(base_path('routes/AcademicYear/SchoolAcademicYear.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/system-academic-year')
                ->group(base_path('routes/AcademicYear/SystemAcademicYear.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/semester-timetable')
                ->group(base_path('routes/SemesterTimetable/SemesterTimetable.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/semester-timetable/version')
                ->group(base_path('routes/SemesterTimetable/SemesterTimetableVersion.php'));

            Route::middleware(['auth:sanctum'])->prefix('api/v1/semester-timetable/constraints')
                ->group(base_path('routes/SemTimetableConstraint/Constraint.php'));

            Route::middleware(['auth:sanctum'])->prefix('api/v1/semester-timetable/constraints-category')
                ->group(base_path('routes/SemTimetableConstraint/ConstraintCategory.php'));

            Route::middleware(['auth:sanctum'])->prefix('api/v1/semester-timetable/constraints-type')
                ->group(base_path('routes/SemTimetableConstraint/ConstraintType.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class,])->prefix('api/v1/joint-course')
                ->group(base_path('routes/JointCourse/JointCourse.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class,])->prefix('api/v1/joint-course-slot')
                ->group(base_path('routes/JointCourse/JointCourseSlot.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/joint-course-timetable')
                ->group(base_path('routes/JointCourse/JointCourseTimetable.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/exam-joint-course-timetable')
                ->group(base_path('routes/ExamJointCourse/ExamJointCourseTimetable.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/semester-timetable-interpreter')
                ->group(base_path('routes/SemesterTimetable/SemesterTimetableInterpreter.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/semester-timetable-parser')
                ->group(base_path('routes/TimetableParser/SemesterTimetableParser.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/invigilator')
                ->group(base_path('routes/Invigilator/Invigilator.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class, CheckSchoolAdminAccountStatus::class])->prefix('api/v1/evaluation-helper')
                ->group(base_path('routes/Exam/ExamEvaluationHelper.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class, CheckSchoolAdminAccountStatus::class])->prefix('api/v1/evaluation')
                ->group(base_path('routes/Exam/ExamEvaluation.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/period-duration-type')
                ->group(base_path('routes/PeriodDuration/PeriodDurationType.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])
                ->prefix('api/v1/period-duration')
                ->group(base_path('routes/PeriodDuration/PeriodDuration.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/exam-timetable/version')
                ->group(base_path('routes/Exam/ExamTimetableVersion.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])
                ->prefix('api/v1/semester-timetable-helpers')
                ->group(base_path('routes/SemesterTimetable/SemesterTimetableHelper.php'));

            Route::middleware(['auth:sanctum', IdentifyTenant::class])->prefix('api/v1/system-jobs')
                ->group(base_path('routes/Job/Job.php'));

            Route::middleware(['auth:sanctum'])
                ->prefix('api/v1/qualification')
                ->group(base_path('routes/Qualification/Qualification.php'));
        }
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->replace(
            \Illuminate\Http\Middleware\TrustProxies::class,
            \App\Http\Middleware\TrustProxies::class,
        );

        $middleware->alias([
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // An AppException with a 4xx code is an expected answer (not found,
        // already exists, not allowed yet), not a bug: keep it out of Sentry
        // and the error log so real failures stand out. Registered before
        // Sentry because returning false stops the callbacks after it.
        // Unexpected failures (5xx) are still reported, with their cause.
        $exceptions->report(function (AppException $e) {
            if (\App\Support\Deletion\DeletionGuard::isForeignKeyViolation($e)) {
                return false;
            }
            $code = $e->getCode();
            if (is_int($code) && $code >= 400 && $code < 500) {
                return false;
            }
        });

        Integration::handles($exceptions);

        $exceptions->render(function (AuthException $e, Request $request) {
            if ($request->expectsJson()) {
                return ApiResponseService::error(
                    $e->getMessage(),
                    null,
                    $e->getCode(),
                    [
                        'title' => $e->getTitle(),
                        'description' => $e->getDescription(),
                        'path' => null,
                    ]
                );
            }

            return null;
        });

        // A delete the database refused because other records still use the
        // row is the user's answer, not a server fault: say so plainly.
        $exceptions->render(function (\Illuminate\Database\QueryException $e, Request $request) {
            if ($request->expectsJson() && \App\Support\Deletion\DeletionGuard::isForeignKeyViolation($e)) {
                $fields = \App\Support\Deletion\DeletionGuard::inUseResponseFields();
                return ApiResponseService::error($fields['message'], null, 409, [
                    'title' => $fields['title'],
                    'description' => $fields['description'],
                    'path' => null,
                ]);
            }

            return null;
        });

        $exceptions->render(function (AppException $e, Request $request) {
            if ($request->expectsJson() && $e->getCode() >= 500 && \App\Support\Deletion\DeletionGuard::isForeignKeyViolation($e)) {
                $fields = \App\Support\Deletion\DeletionGuard::inUseResponseFields();
                return ApiResponseService::error($fields['message'], null, 409, [
                    'title' => $fields['title'],
                    'description' => $fields['description'],
                    'path' => null,
                ]);
            }
            if ($request->expectsJson()) {
                return ApiResponseService::error(
                    $e->getMessage(),
                    null,
                    $e->getCode(),
                    [
                        'title' => $e->getTitle(),
                        'description' => $e->getDescription(),
                        'path' => $e->getPath(),
                    ]
                );
            }

            return null;
        });
    })->create();
