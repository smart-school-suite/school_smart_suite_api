<?php

namespace App\SchoolBranchSetting\Registry;

use App\SchoolBranchSetting\Handlers\AdditionalFee\DefaultDueDaysHandler;
use App\SchoolBranchSetting\Handlers\Election\ElectionVoteTieAdministrativeVoteHandler;
use App\SchoolBranchSetting\Handlers\Election\ElectionVoteTieHighestGpaHandler;
use App\SchoolBranchSetting\Handlers\Exam\AutoCreateExamHandler;
use App\SchoolBranchSetting\Handlers\Exam\AutoCreateExamTypesHandler;
use App\SchoolBranchSetting\Handlers\Exam\CaDefaultScoreHandler;
use App\SchoolBranchSetting\Handlers\Exam\ExamDefaultScoreHandler;
use App\SchoolBranchSetting\Handlers\Exam\LevelScoreEntryHandler;
use App\SchoolBranchSetting\Handlers\Exam\ResitDefaultScoreHandler;
use App\SchoolBranchSetting\Handlers\Exam\ScoreEntryHandler;
use App\SchoolBranchSetting\Handlers\GradeScale\AllowedLetterGradeHandler;
use App\SchoolBranchSetting\Handlers\GradeScale\MaxGpaHandler;
use App\SchoolBranchSetting\Handlers\GradeScale\PassingGpaHandler;
use App\SchoolBranchSetting\Handlers\Graduation\GraduationFeeHandler;
use App\SchoolBranchSetting\Handlers\Graduation\GraduationGeneralBillingFee;
use App\SchoolBranchSetting\Handlers\Graduation\LevelGraduationFeeBillingHandler;
use App\SchoolBranchSetting\Handlers\Graduation\LevelGraduationFeeHandler;
use App\SchoolBranchSetting\Handlers\Level\LevelListHandler;
use App\SchoolBranchSetting\Handlers\Level\LevelRegistrationFeeHandler;
use App\SchoolBranchSetting\Handlers\Level\LevelSpecialtyAutoCreateHandler;
use App\SchoolBranchSetting\Handlers\Level\LevelStartHandler;
use App\SchoolBranchSetting\Handlers\Level\LevelTuitionFeeHandler;
use App\SchoolBranchSetting\Handlers\Promotion\ChargeStudentRegistrationFeeHandler;
use App\SchoolBranchSetting\Handlers\Promotion\MaxAdditionalFeeDebtHandler;
use App\SchoolBranchSetting\Handlers\Promotion\MaxCarryOverHandler;
use App\SchoolBranchSetting\Handlers\Promotion\MaxResitHandler;
use App\SchoolBranchSetting\Handlers\Promotion\MaxTuitionFeeDebtHandler;
use App\SchoolBranchSetting\Handlers\Promotion\MinAverageGpaHandler;
use App\SchoolBranchSetting\Handlers\Resit\ResitGeneralBillingFeeHandler;
use App\SchoolBranchSetting\Handlers\Resit\ResitGeneralBillingHandler;
use App\SchoolBranchSetting\Handlers\Resit\ResitLevelBillingFeeHandler;
use App\SchoolBranchSetting\Handlers\Resit\ResitLevelBillingHandler;
use App\SchoolBranchSetting\Handlers\Resit\ResitLevelScheduleHandler;
use App\SchoolBranchSetting\Handlers\Resit\ResitRequirePaymentHandler;
use App\SchoolBranchSetting\Handlers\Resit\ResitScheduleHandler;
use App\SchoolBranchSetting\Handlers\Transfer\BlockTransferWhenTuitionOwedHandler;
use App\SchoolBranchSetting\Handlers\AutoCreation\AutoCreateEnabledHandler;
use App\SchoolBranchSetting\Handlers\AutoCreation\AutoCreateLevelsHandler;
use App\SchoolBranchSetting\Handlers\AutoCreation\AutoCreateScopeHandler;
use App\SchoolBranchSetting\Handlers\AutoCreation\AutoCreateRequireStudentsHandler;
use App\SchoolBranchSetting\Handlers\Semester\MaxSemestersPerYearHandler;
use App\SchoolBranchSetting\Handlers\SemesterTimetable\IgnoreTeacherPreferenceHandler;
use App\SchoolBranchSetting\Handlers\SemesterTimetable\RespectTeacherPreferenceHandler;
use App\SchoolBranchSetting\Handlers\SemesterTimetable\SchoolDayHoursHandler;
use App\SchoolBranchSetting\Handlers\SemesterTimetable\TimetablePeriodDurationHandler;
use App\SchoolBranchSetting\Handlers\ExamTimetable\ExamDayHoursHandler;
use App\SchoolBranchSetting\Handlers\ExamTimetable\ExamSessionDurationHandler;

class SettingUpdateRegistry
{
  public function handlers(): array {
      return [

          'additionalFee.default_due_days' => DefaultDueDaysHandler::class,
          //

          'promotion.max_tuition_fee_debt' => MaxTuitionFeeDebtHandler::class,
          'promotion.max_additional_fee_debt' => MaxAdditionalFeeDebtHandler::class,
          'promotion.max_carry_overs' => MaxCarryOverHandler::class,
          'promotion.min_gpa' => MinAverageGpaHandler::class,
          'promotion.bill_student_registration_fee' => ChargeStudentRegistrationFeeHandler::class,
          'promotion.max_resits' => MaxResitHandler::class,
          //

          'resitFee.generalBilling' => ResitGeneralBillingHandler::class,
          'resitFee.levelBilling' =>  ResitLevelBillingHandler::class,
          'resitFee.generalBillingFee' => ResitGeneralBillingFeeHandler::class,
          'resitFee.levelBillingFee' => ResitLevelBillingFeeHandler::class,
          'resit.schedule' => ResitScheduleHandler::class,
          'resit.level_schedule' => ResitLevelScheduleHandler::class,
          'resit.require_payment_for_evaluation' => ResitRequirePaymentHandler::class,
          'resit.publish_before_full_evaluation' => AutoCreateExamHandler::class,
          //

          'grade.max_gpa' => MaxGpaHandler::class,
          'grade.passing_gpa' => PassingGpaHandler::class,
          'grade.allowed_letter_grades' => AllowedLetterGradeHandler::class,
          //

          'graduation.fee_enabled' => GraduationFeeHandler::class,
          'graduation.fee' => GraduationGeneralBillingFee::class,
          'graduation.level_graduation_fee_enabled' => LevelGraduationFeeHandler::class,
          'graduation.level_graduation_fee' => LevelGraduationFeeBillingHandler::class,
          //

          'level.start' => LevelStartHandler::class,
          'level.allowed_levels' => LevelListHandler::class,
          'specialties.auto_generate_levels' => LevelSpecialtyAutoCreateHandler::class,
          'specialties.auto_generate_for_levels' => LevelListHandler::class,
          'level.registration_fees' => LevelRegistrationFeeHandler::class,
          'level.tuition_fees' => LevelTuitionFeeHandler::class,
          //

          'exam.auto_create' => AutoCreateExamHandler::class,
          'exam.auto_create_levels' => LevelListHandler::class,
          'exam.auto_create_types' => AutoCreateExamTypesHandler::class,
          'exam.auto_attach_grade_scale' => AutoCreateExamHandler::class,
          'exam.ca_default_max_score' => CaDefaultScoreHandler::class,
          'exam.exam_default_max_score' => ExamDefaultScoreHandler::class,
          'exam.resit_exam_default_max_score' => ResitDefaultScoreHandler::class,
          'exam.score_entry' => ScoreEntryHandler::class,
          'exam.level_score_entry' => LevelScoreEntryHandler::class,
          'exam.publish_before_full_evaluation' => AutoCreateExamHandler::class,

          //

          'semester.max_per_academic_year' => MaxSemestersPerYearHandler::class,
          'semester.auto_create_enabled' => AutoCreateEnabledHandler::class,
          'semester.auto_create_levels' => AutoCreateLevelsHandler::class,
          'semester.auto_create_across_levels' => AutoCreateScopeHandler::class,
          'semester.auto_create_across_specialty' => AutoCreateScopeHandler::class,
          'semester.auto_create_across_department_levels' => AutoCreateScopeHandler::class,
          'semester.auto_create_across_department_specialty' => AutoCreateScopeHandler::class,
          'semester.auto_create_require_students' => AutoCreateRequireStudentsHandler::class,
          //

          'academic_year.auto_create_enabled' => AutoCreateEnabledHandler::class,
          'academic_year.auto_create_levels' => AutoCreateLevelsHandler::class,
          'academic_year.auto_create_across_levels' => AutoCreateScopeHandler::class,
          'academic_year.auto_create_across_specialty' => AutoCreateScopeHandler::class,
          'academic_year.auto_create_across_department_levels' => AutoCreateScopeHandler::class,
          'academic_year.auto_create_across_department_specialty' => AutoCreateScopeHandler::class,
          'academic_year.auto_create_require_students' => AutoCreateRequireStudentsHandler::class,

          //
          'timetable.respect_teacher_preference' => RespectTeacherPreferenceHandler::class,
          'timetable.ignore_teacher_preference' => IgnoreTeacherPreferenceHandler::class,
          'timetable.period_duration' => TimetablePeriodDurationHandler::class,
          'timetable.school_day_start' => SchoolDayHoursHandler::class,
          'timetable.school_day_end' => SchoolDayHoursHandler::class,
          //

          'examTimetable.session_duration' => ExamSessionDurationHandler::class,
          'examTimetable.day_start' => ExamDayHoursHandler::class,
          'examTimetable.day_end' => ExamDayHoursHandler::class,

          //
          'election_tie_breaker.highest_gpa_winner' => ElectionVoteTieHighestGpaHandler::class,
          'election_tie_breaker.highest_admin_votes' => ElectionVoteTieAdministrativeVoteHandler::class,

          'transfer.block_when_tuition_owed' => BlockTransferWhenTuitionOwedHandler::class,

      ];
  }
}
