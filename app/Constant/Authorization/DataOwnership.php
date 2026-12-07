<?php

namespace App\Constant\Authorization;

use App\Http\Controllers;

/**
 * Who controls each kind of data.
 *
 * - School data has a school_branch_id or school_id column. School
 *   administrators manage it, each in their own branch, with the permissions
 *   in PermissionRegistry.
 * - Platform data is shared by every school: reference lists, subscription
 *   plans, payment methods, timetable rules. Schools read it and never change
 *   it. Only SSS platform administrators do (AdminCan::platform()).
 *
 * Every table without a school_branch_id or school_id column is listed
 * below. DataOwnershipTest fails when a new one is not, or when a write
 * route of a platform controller can be called by a school.
 */
final class DataOwnership
{
    /**
     * Platform data: table => the controllers that change it. Tables with no
     * controller are maintained by seeders only.
     */
    public const PLATFORM = [
        'activation_code_types' => [Controllers\ActivationCode\ActivationCodeTypeController::class],
        'affiliate_applications' => [],
        'affiliate_payouts' => [],
        'affiliates' => [],
        'asset_upload_policies' => [],
        'badge_categories' => [],
        'badge_types' => [],
        'constraint_blockers' => [],
        'constraint_categories' => [Controllers\SemTimetableConstraint\ConstraintCategoryController::class],
        'constraint_types' => [Controllers\SemTimetableConstraint\ConstraintTypeController::class],
        'countries' => [Controllers\Country\CountryController::class],
        'course_types' => [Controllers\Course\CourseTypeController::class],
        'event_tags' => [Controllers\SchoolEvent\SchoolEventTagController::class],
        'exam_types' => [Controllers\ExamType\ExamTypeController::class],
        'features' => [Controllers\SubscriptionPlan\FeatureController::class],
        'genders' => [Controllers\Gender\GenderController::class],
        'grade_scale_categories' => [Controllers\GradeScale\GradeScaleCategoryController::class],
        'hall_types' => [Controllers\Hall\HallTypeController::class],
        'installments' => [Controllers\TuitionFee\TuitionFeeInstallmentController::class],
        'labels' => [Controllers\Announcement\AnnouncementLabelController::class],
        'letter_grades' => [Controllers\LetterGrade\LetterGradeController::class],
        'level_types' => [],
        'levels' => [Controllers\Level\LevelController::class],
        'payment_method' => [Controllers\PaymentMethod\PaymentMethodController::class],
        'payment_method_categories' => [Controllers\PaymentMethod\PaymentMethodCategoryController::class],
        'period_duration_types' => [Controllers\PeriodDuration\PeriodDurationTypeController::class],
        'period_durations' => [Controllers\PeriodDuration\PeriodDurationController::class],
        'plan_features' => [Controllers\SubscriptionPlan\PlanFeatureController::class],
        'plan_rec_conds' => [],
        'plan_rec_copies' => [],
        'plan_recs' => [],
        'plans' => [Controllers\SubscriptionPlan\PlanController::class],
        'qualifications' => [Controllers\Qualification\QualificationController::class],
        'sem_blocker_categories' => [],
        'sem_blockers' => [],
        'sem_constraints' => [],
        'semesters' => [Controllers\Semester\SemesterController::class],
        'setting_categories' => [],
        'setting_definations' => [],
        'stu_par_relationships' => [],
        'student_sources' => [Controllers\Student\StudentSourceController::class],
        'system_academic_years' => [],
        'system_job_categories' => [],
        'tags' => [Controllers\Announcement\AnnouncementTagController::class],
    ];

    /**
     * School data without its own school column: it belongs to a school
     * through the record it hangs off.
     */
    public const SCHOOL_THROUGH_PARENT = [
        'schools' => 'the school itself',
        'resit_results' => 'a resit candidate of the branch',
        'system_jobs' => 'the branch that started the job (context, initiated_by)',
        'notifications' => 'the user notified',
    ];

    /**
     * Framework, sign-in and role/permission tables, never edited as data.
     */
    public const INTERNAL = [
        'cache', 'cache_locks', 'failed_jobs', 'job_batches', 'jobs', 'migrations', 'sessions',
        'otp', 'password_reset_tokens', 'personal_access_tokens', 'app_admin',
        'permissions', 'permission_categories', 'model_has_permissions', 'model_has_roles', 'role_has_permissions',
    ];

    /**
     * Platform-only actions that are not about platform data: managing SSS
     * staff and sending test notifications.
     */
    public const PLATFORM_ACTIONS = [
        Controllers\EdumanageAdminController::class,
        Controllers\Auth\AppAdmin\CreateAppAdminController::class,
        Controllers\Notification\NotificationController::class . '@testNotification',
    ];

    /**
     * @return array<class-string, true>
     */
    public static function platformControllers(): array
    {
        $controllers = [];
        foreach (self::PLATFORM as $list) {
            foreach ($list as $controller) {
                $controllers[$controller] = true;
            }
        }

        return $controllers;
    }
}
