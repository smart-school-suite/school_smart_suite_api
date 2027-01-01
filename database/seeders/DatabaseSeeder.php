<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $this->call(CountrySeeder::class);
        $this->call(FeatureSeeder::class);
        $this->call(PlanSeeder::class);
        $this->call(LevelTypeSeeder::class);
        $this->call(PermissionCategorySeeder::class);
        $this->call(RoleSeeder::class);
        $this->call(PermissionSeeder::class);
        $this->call(AssignPermissionToRoles::class);
        $this->call(InstallmentSeeder::class);
        $this->call(AnnouncementSeeder::class);
        $this->call(SemesterSeeder::class);
        $this->call(LetterGradeSeeder::class);
        $this->call(ExamTypeSeeder::class);
        $this->call(GradeCategorySeeder::class);
        $this->call(SettingCategorySeeder::class);
        $this->call(SettingDefinationSeeder::class);
        // New settings reach existing schools; existing values are kept.
        $this->call(SyncSchoolBranchSettingSeeder::class);
        $this->call(BranchSubscriptionSeeder::class);
        $this->call(StudentParentRelationshipSeeder::class);
        $this->call(LevelSeeder::class);
        $this->call(ActivationCodeTypeSeeder::class);
        $this->call(FeaturePlanSeeder::class);
        $this->call(StudentCredentials::class);
        $this->call(UserBadgeSeeder::class);
        $this->call(SystemAcademicYearSeeder::class);
        $this->call(PeriodDurationSeeder::class);
        $this->call(JobCategorySeeder::class);
        $this->call(PaymentMethodCategorySeeder::class);
        $this->call(PaymentMethodSeeder::class);
        $this->call(AssetPolicySeeder::class);
        $this->call(CourseTypeSeeder::class);
        $this->call(HallTypeSeeder::class);
        $this->call(QualificationSeeder::class);
        $this->call(TagSeeder::class);
        $this->call(EventTagSeeder::class);
        // Semester timetable constraints and blockers (reference data the
        // constraint endpoints list); updateOrCreate by key, safe to repeat.
        $this->call(TimetableConstraintSeeder::class);
        // Reports teachers without a school branch; the migration already moved them.
        $this->call(TeacherSchoolBranchSeeder::class);
        // Gives existing students their enrolment and reports those needing attention; never duplicates one.
        $this->call(StudentEnrollmentSeeder::class);
    }
}
