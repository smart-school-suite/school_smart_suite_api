<?php

namespace Database\Seeders;

use App\Models\Educationlevels;
use Illuminate\Database\Seeder;
use App\Models\SettingCategory;
use App\Models\SettingDefination;
use App\Models\SchoolBranchSetting;
use Illuminate\Support\Facades\DB;
use App\Models\LetterGrade;

class SettingDefinationSeeder extends Seeder
{
    /** Every key defined in this seeder; anything else in the table is removed. */
    private array $definedKeys = [];

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $this->studentAdditionalFeeSetting();
        $this->studentPromotionSettingDefination();
        $this->timetableSettingDefination();
        $this->examTimetableSettingDefination();
        $this->resitSettingDefination();
        $this->examSettingDefination();
        $this->gradeSettingDefination();
        $this->electionTieBreakerSettingDefination();
        $this->levelSetting();
        $this->graduationSetting();
        $this->semesterSetting();
        $this->academicYearSetting();
        $this->notificationSetting();
        $this->studentTransferSetting();

        app(AutoCreationSettingsUpgrade::class)->run();
        $this->removeUndefinedSettings();
    }

    /**
     * Delete setting definitions that are no longer listed here, together
     * with every school's value for them. school_branch_settings has no
     * cascade on setting_defination_id, so its rows go first.
     */
    private function removeUndefinedSettings(): void
    {
        if (empty($this->definedKeys)) {
            return;
        }

        $removed = SettingDefination::whereNotIn('key', $this->definedKeys)->pluck('key', 'id');

        if ($removed->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($removed) {
            SchoolBranchSetting::whereIn('setting_defination_id', $removed->keys())->delete();
            SettingDefination::whereIn('id', $removed->keys())->delete();
        });

        $this->command?->info('Removed settings no longer defined: ' . $removed->implode(', '));
    }


    public function studentTransferSetting(): void
    {
        $this->seedDefinitions('Student Transfer Settings', [
            [
                'key' => 'transfer.block_when_tuition_owed',
                'label' => 'Block Transfers to Other Schools While Tuition Is Owed',
                'data_type' => 'boolean',
                'default_value' => true,
                'description' => 'When on, a transfer request to another school cannot be sent for a student who still owes tuition fees at this school branch: the fees must be paid first. When off, the request can be sent and the debt stays recorded here. Transfers between the branches of this school are never blocked.',
            ],
        ]);
    }

    public function notificationSetting(): void
    {
        $this->seedDefinitions('Notification Settings', [
            [
                'key' => 'notification.push_enabled',
                'label' => 'Push Notifications',
                'data_type' => 'boolean',
                'default_value' => true,
                'description' => 'Whether students, teachers and staff of this school receive push notifications on their phones by default. Each person can still turn push on or off, or per category, in the app. Notifications always appear in the in-app list whatever this is set to.',
            ],
        ]);
    }

    public function studentAdditionalFeeSetting(): void
    {
        $settingDefs = [
            [
                'key' => 'additionalFee.default_due_days',
                'label' => 'Default Due Period (Days)',
                'data_type' => 'integer',
                'default_value' => 30,
                'description' => 'The number of days from the day a student is billed an additional fee to its due date, used whenever no due date is entered. For example, 10 makes a fee billed today due in 10 days. A due date entered when billing always takes precedence.',
            ],
        ];

        $this->seedDefinitions('Student Additional Fee Settings', $settingDefs);
    }
    public function studentPromotionSettingDefination(): void
    {
        $promotionSettingDefs = [
            [
                'key' => 'promotion.min_gpa',
                'label' => 'Minimum Average GPA for Promotion',
                'data_type' => 'decimal',
                'default_value' => 2.00,
                'description' => 'The minimum Grade Point Average (GPA) a student must attain to qualify for promotion to the next academic level.',
            ],
            [
                'key' => 'promotion.max_tuition_fee_debt',
                'label' => 'Maximum Outstanding Tuition Fees',
                'data_type' => 'decimal',
                'default_value' => 300000.00,
                'description' => 'The maximum outstanding tuition fee balance a student may owe and still qualify for promotion. Students whose outstanding tuition fees exceed this amount will not meet this promotion criterion.',
            ],
            [
                'key' => 'promotion.max_additional_fee_debt',
                'label' => 'Maximum Outstanding Additional Fees',
                'data_type' => 'decimal',
                'default_value' => 50000.00,
                'description' => 'The maximum outstanding balance a student may owe for additional school fees, such as library, laboratory, or other non-tuition charges, and still qualify for promotion.',
            ],
            [
                'key' => 'promotion.max_carry_overs',
                'label' => 'Maximum Carry-Over Courses',
                'data_type' => 'integer',
                'default_value' => 5,
                'description' => 'The maximum number of failed courses from a previous academic level that a student may carry over and still qualify for promotion to the next level.',
            ],
            [
                'key' => 'promotion.max_resits',
                'label' => 'Maximum Resits',
                'data_type' => 'integer',
                'default_value' => 2,
                'description' => 'The maximum number of resit examinations a student may have and still qualify for promotion to the next academic level.',
            ],
            [
                'key' => 'promotion.bill_student_registration_fee',
                'label' => 'Charge Registration Fee Upon Promotion',
                'data_type' => 'boolean',
                'default_value' => true,
                'description' => 'When enabled, students are charged the applicable registration fee when they are promoted to the next academic level. Disable this option if students should not be charged a registration fee upon promotion.',
            ],
        ];

        $this->seedDefinitions('Student Promotion Setting', $promotionSettingDefs);
    }
    public function timetableSettingDefination(): void
    {
        $settingDefs = [
            [
                'key' => 'timetable.ignore_teacher_preference',
                'label' => 'Ignore Teacher Scheduling Preferences',
                'data_type' => 'boolean',
                'default_value' => false,
                'description' => 'When enabled, the timetable generator may disregard teachers’ preferred teaching times and scheduling restrictions when assigning lessons. This gives the system greater scheduling flexibility but may result in lessons being scheduled outside teachers’ stated preferences or availability.',
            ],
            [
                'key' => 'timetable.respect_teacher_preference',
                'label' => 'Respect Teacher Scheduling Preferences',
                'data_type' => 'boolean',
                'default_value' => true,
                'description' => 'When enabled, the timetable generator considers teachers’ preferred teaching times and scheduling restrictions when assigning lessons. This helps produce timetables that accommodate teacher availability and scheduling preferences wherever possible.',
            ],
            [
                'key' => 'timetable.period_duration',
                'label' => 'Teaching Period Duration',
                'data_type' => 'integer',
                'default_value' => 60,
                'description' => 'The duration of each teaching period, measured in minutes. This value determines the length of an individual lesson period when generating the timetable.',
            ],
            [
                'key' => 'timetable.school_day_start',
                'label' => 'School Day Opening Time',
                'data_type' => 'string',
                'default_value' => '08:00',
                'description' => 'The time the school day begins, in 24-hour HH:MM format. Lessons are only scheduled from this time onwards.',
            ],
            [
                'key' => 'timetable.school_day_end',
                'label' => 'School Day Closing Time',
                'data_type' => 'string',
                'default_value' => '17:00',
                'description' => 'The time the school day ends, in 24-hour HH:MM format. Lessons are only scheduled to finish by this time.',
            ],
        ];

        $this->seedDefinitions('Timetable Settings', $settingDefs);
    }
    public function examTimetableSettingDefination(): void
    {
        $this->seedDefinitions('Exam Timetable Settings', [
            [
                'key' => 'examTimetable.session_duration',
                'label' => 'Default Exam Length',
                'data_type' => 'integer',
                'default_value' => 120,
                'description' => 'How long an exam lasts, in minutes, unless a course is given its own length. New exam and resit timetables start with this length.',
            ],
            [
                'key' => 'examTimetable.day_start',
                'label' => 'Exam Day Start Time',
                'data_type' => 'string',
                'default_value' => '08:00',
                'description' => 'The time exams can start from, in 24-hour HH:MM format. New exam and resit timetables start with these exam hours.',
            ],
            [
                'key' => 'examTimetable.day_end',
                'label' => 'Exam Day End Time',
                'data_type' => 'string',
                'default_value' => '17:00',
                'description' => 'The time the last exam must end by, in 24-hour HH:MM format. New exam and resit timetables start with these exam hours.',
            ],
        ]);
    }
    public function resitSettingDefination(): void
    {
        $settingDefs = [
            [
                'key' => 'resitFee.generalBilling',
                'label' => 'Use a Standard Resit Fee',
                'data_type' => 'boolean',
                'default_value' => true,
                'description' => 'Charge the same resit examination fee for every course, regardless of the student’s academic level.',
            ],
            [
                'key' => 'resitFee.levelBilling',
                'label' => 'Use Different Resit Fees by Academic Level',
                'data_type' => 'boolean',
                'default_value' => false,
                'description' => 'Set different resit examination fees for each academic level. Choose this option if students at different levels should pay different amounts.',
            ],
            [
                'key' => 'resitFee.generalBillingFee',
                'label' => 'Standard Resit Fee Amount',
                'data_type' => 'decimal',
                'default_value' => 3000.00,
                'description' => 'The amount students must pay for each course they resit when the standard resit fee option is selected.',
            ],
            [
                'key' => 'resitFee.levelBillingFee',
                'label' => 'Resit Fees by Academic Level',
                'data_type' => 'json',
                'default_value' => '[]',
                'description' => 'Set the resit examination fee for each academic level, such as Level 100 or Level 200. These amounts apply when different fees by academic level are enabled.',
            ],
            [
                'key' => 'resit.schedule',
                'label' => 'When Resits Are Written',
                'data_type' => 'string',
                'default_value' => 'end_of_semester',
                'description' => 'At the end of each semester: a First Semester Resit and a Second Semester Resit, each created once that semester\'s exam has been evaluated. At the end of the year: one End of Year Resit for every course failed in the first and second semester, created once the second semester exam has been evaluated. By level: each level follows the timing chosen for it in Resit Timing by Academic Level.',
            ],
            [
                'key' => 'resit.level_schedule',
                'label' => 'Resit Timing by Academic Level',
                'data_type' => 'json',
                'default_value' => '[]',
                'description' => 'Choose for each academic level whether its resits are written at the end of each semester or at the end of the year. A level not set here writes its resits at the end of each semester. Only applies when When Resits Are Written is set to By level.',
            ],
            [
                'key' => 'resit.require_payment_for_evaluation',
                'label' => 'Only Evaluate Paid Resits',
                'data_type' => 'boolean',
                'default_value' => false,
                'description' => 'When on, a student is only evaluated on the resits they have paid for. A student with resits in Maths, Chemistry and Biology who has paid for Maths and Chemistry only can be given scores in Maths and Chemistry; Biology cannot be scored until it is paid. Each attempt is paid for: a student who fails a resit pays again before their next attempt is evaluated. Scores already entered can still be corrected.',
            ],
            [
                'key' => 'resit.publish_before_full_evaluation',
                'label' => 'Publish Resit Results Before Every Candidate Is Evaluated',
                'data_type' => 'boolean',
                'default_value' => false,
                'description' => 'When on, a resit exam\'s results can be published even if some or none of its candidates have been evaluated yet. Students who are evaluated see their resit results and are notified; a student not yet evaluated sees theirs, and is notified, once their resit scores are entered. When off, every candidate must be evaluated before the results can be published.',
            ],
        ];

        $this->seedDefinitions('Resit Settings', $settingDefs);
    }
    public function examSettingDefination(): void
    {
        $levelIds = Educationlevels::whereHas("levelType", function ($query) {
            $query->where("program_name", "level_start_100");
        })->pluck('id')->values()->all();

        $settingDefs = [
            [
                'key' => 'exam.auto_create',
                'label' => 'Automatically Create Exams for Matching Semesters',
                'data_type' => 'boolean',
                'default_value' => true,
                'description' => 'When on, creating an exam also creates it for every other specialty whose semester has the same start and end dates, at the levels chosen below. Specialties without students, or that already have this exam, are skipped.',
            ],
            [
                'key' => 'exam.auto_create_levels',
                'label' => 'Levels for Automatic Exam Creation',
                'data_type' => 'json',
                'default_value' => $levelIds,
                'description' => 'Only specialties at the selected levels get the exam automatically. The specialty an exam is created for always gets it. Only applies when Automatically Create Exams for Matching Semesters is on.',
            ],
            [
                'key' => 'exam.auto_create_types',
                'label' => 'Exams to Create Automatically',
                'data_type' => 'string',
                'default_value' => 'ca_and_exam',
                'description' => 'Which exams are created automatically for matching semesters: the CA and the Exam, or the CA only. Only applies when Automatically Create Exams for Matching Semesters is on.',
            ],
            [
                'key' => 'exam.auto_attach_grade_scale',
                'label' => 'Attach Matching Grade Scale',
                'data_type' => 'boolean',
                'default_value' => true,
                'description' => 'When on, a new exam gets your grade scale for its exam type (CA or Exam) with the same max score, when exactly one fits. If none or several fit, attach one by hand.',
            ],
            [
                'key' => 'exam.ca_default_max_score',
                'label' => 'Maximum Continuous Assessment Score',
                'data_type' => 'decimal',
                'default_value' => 30,
                'description' => 'The maximum score students can earn in Continuous Assessment (CA). This score contributes to the overall course result.',
            ],
            [
                'key' => 'exam.exam_default_max_score',
                'label' => 'Maximum Final Exam Score',
                'data_type' => 'decimal',
                'default_value' => 70,
                'description' => 'The maximum score students can earn in the final examination. This score contributes to the overall course result.',
            ],
            [
                'key' => 'exam.resit_exam_default_max_score',
                'label' => 'Maximum Resit Exam Score',
                'data_type' => 'decimal',
                'default_value' => 100,
                'description' => 'The maximum score a student can earn in a resit examination.',
            ],
            [
                'key' => 'exam.score_entry',
                'label' => 'Who Enters Exam Scores',
                'data_type' => 'string',
                'default_value' => 'admin',
                'description' => 'Who enters the CA and exam scores of students. School administration: only here. Teachers: each teacher, in the teacher app, for the courses they teach. Both: either can add, change and remove scores. By level: each level follows Score Entry by Academic Level. Resits are always evaluated by the school administration.',
            ],
            [
                'key' => 'exam.level_score_entry',
                'label' => 'Score Entry by Academic Level',
                'data_type' => 'json',
                'default_value' => '[]',
                'description' => 'Choose for each academic level whether the school administration, the teachers, or both enter its CA and exam scores. A level not set here is left to the school administration. Only applies when Who Enters Exam Scores is set to By level.',
            ],
            [
                'key' => 'exam.publish_before_full_evaluation',
                'label' => 'Publish Results Before Every Candidate Is Evaluated',
                'data_type' => 'boolean',
                'default_value' => false,
                'description' => 'When on, an exam\'s results can be published even if some or none of its candidates have been evaluated yet. Students who are evaluated see their results and are notified; a student not yet evaluated sees their result, and is notified, once their last mark is entered. When off, every candidate must be evaluated before the results can be published.',
            ],
        ];

        $this->seedDefinitions('Exam Settings', $settingDefs);
    }
    public function gradeSettingDefination(): void
    {
        $letterGrades = LetterGrade::all();

        $settingDefs = [
            [
                'key' => 'grade.max_gpa',
                'label' => 'Maximum Attainable GPA',
                'data_type' => 'decimal',
                'default_value' => 4.00,
                'description' => 'The highest possible Grade Point Average (GPA) a student can achieve. This defines the GPA scale for the institution (e.g., 4.0, 5.0, or 7.0).',
            ],
            [
                'key' => 'grade.passing_gpa',
                'label' => 'Minimum Passing GPA',
                'data_type' => 'decimal',
                'default_value' => 2.00,
                'description' => 'The lowest cumulative Grade Point Average (GPA) required for a student to be considered in Good Academic Standing and to be eligible for promotion or graduation.',
            ],
            [
                'key' => 'grade.allowed_letter_grades',
                'label' => 'Defined Letter Grade Scheme',
                'data_type' => 'json',
                'default_value' => json_encode($letterGrades->toArray()),
                'description' => 'Allowed Letter Grades For All Evaluation Within the institution',
            ],
        ];

        $this->seedDefinitions('Grade Settings', $settingDefs);
    }
    public function electionTieBreakerSettingDefination(): void
    {
        $settingDefs = [
            [
                'key' => 'election_tie_breaker.highest_gpa_winner',
                'label' => 'Use Highest GPA to Resolve Ties',
                'data_type' => 'boolean',
                'default_value' => true,
                'description' => 'When enabled, the candidate with the highest cumulative Grade Point Average (GPA) wins if two or more candidates receive the same number of votes.',
            ],
            [
                'key' => 'election_tie_breaker.highest_admin_votes',
                'label' => 'Allow Administrative Votes to Resolve Ties',
                'data_type' => 'boolean',
                'default_value' => true,
                'description' => 'When enabled, designated election administrators or committee members can cast additional votes to resolve a tie when the GPA method is disabled or does not determine a winner.',
            ],
        ];

        $this->seedDefinitions('Election Setting', $settingDefs);
    }
    public function levelSetting(): void
    {
        $levels = Educationlevels::whereHas("levelType", function ($query) {
            $query->where("program_name", "level_start_100");
        })->get();

        $settingDefs = [
            [
                'key' => 'level.start',
                'label' => 'Starting Academic Level',
                'data_type' => 'string',
                'default_value' => "level_start_100",
                'description' => 'The academic level at which students begin their studies at your institution, such as Level 100, Level 200, or Level 300.',
            ],
            [
                'key' => 'level.allowed_levels',
                'label' => 'Levels Offered by the School',
                'data_type' => 'json',
                'default_value' => $levels->pluck('id')->values()->all(),
                'description' => 'The academic levels your school runs. Only these levels can be chosen when creating specialties, importing data or setting up other options.',
            ],
            [
                'key' => 'specialties.auto_generate_levels',
                'label' => 'Automatically Create Specialties Across All Levels',
                'data_type' => 'boolean',
                'default_value' => true,
                'description' => 'When enabled, creating a specialty also creates it at the levels chosen in Levels for Automatic Specialty Creation. Disable this option if you prefer to create specialties for each level individually.',
            ],
            [
                'key' => 'specialties.auto_generate_for_levels',
                'label' => 'Levels for Automatic Specialty Creation',
                'data_type' => 'json',
                'default_value' => $levels->pluck('id')->values()->all(),
                'description' => 'The levels a specialty is also created at automatically. The level a specialty is created for always receives it. Only applies when Automatically Create Specialties Across All Levels is on.',
            ],
            [
                'key' => 'level.registration_fees',
                'label' => 'Registration Fees by Academic Level',
                'data_type' => 'json',
                'default_value' => json_encode($levels->map(fn($l) => [
                    'level_id' => $l->id,
                    'fee' => 50000
                ])),
                'description' => 'Set the registration fee for each academic level. Students are charged the fee configured for their level when registration fees apply.',
            ],
            [
                'key' => 'level.tuition_fees',
                'label' => 'Tuition Fees by Academic Level',
                'data_type' => 'json',
                'default_value' => json_encode($levels->map(fn($l) => [
                    'level_id' => $l->id,
                    'fee' => 350000
                ])),
                'description' => 'Set the tuition fee for each academic level. Students are charged the tuition fee configured for their level.',
            ],
        ];

        $this->seedDefinitions('Level Settings', $settingDefs);
    }
    public function graduationSetting(): void
    {
        $settingDefs = [
            [
                'key' => 'graduation.fee_enabled',
                'label' => 'Charge a Graduation Fee',
                'data_type' => 'boolean',
                'default_value' => true,
                'description' => 'When enabled, students are required to pay the applicable graduation fee before completing graduation clearance.',
            ],
            [
                'key' => 'graduation.fee',
                'label' => 'Standard Graduation Fee Amount',
                'data_type' => 'decimal',
                'default_value' => 50000,
                'description' => 'The graduation fee charged to eligible students when the standard fee option is used, regardless of their academic level.',
            ],
            [
                'key' => 'graduation.level_graduation_fee_enabled',
                'label' => 'Use Different Graduation Fees by Academic Level',
                'data_type' => 'boolean',
                'default_value' => false,
                'description' => 'When enabled, graduation fees can be set separately for each academic level instead of using one standard amount for all eligible students.',
            ],
            [
                'key' => 'graduation.level_graduation_fee',
                'label' => 'Graduation Fees by Academic Level',
                'data_type' => 'json',
                'default_value' => '[]',
                'description' => 'Set the graduation fee for each academic level. These amounts apply when different fees by academic level are enabled.',
            ],
        ];

        $this->seedDefinitions('Graduation Settings', $settingDefs);
    }
    public function semesterSetting(): void
    {
        $levelIds = Educationlevels::whereHas("levelType", function ($query) {
            $query->where("program_name", "level_start_100");
        })->pluck('id')->values()->all();

        $settingDefs = [
            [
                'key' => 'semester.max_per_academic_year',
                'label' => 'Number of Semesters',
                'data_type' => 'integer',
                'default_value' => 2,
                'description' => 'The maximum number of semesters in an academic year. Semesters beyond this number cannot be created.',
            ],
            ...$this->autoCreationDefinitions('semester.auto_create_', 'semesters', 'Semester', '', $levelIds),
        ];

        $this->seedDefinitions('Semester Settings', $settingDefs);
    }
    public function academicYearSetting(): void
    {
        $levelIds = Educationlevels::whereHas("levelType", function ($query) {
            $query->where("program_name", "level_start_100");
        })->pluck('id')->values()->all();

        $settingDefs = [
            ...$this->autoCreationDefinitions('academic_year.auto_create_', 'academic years', 'Academic Year', 'Academic Years ', $levelIds),
        ];

        $this->seedDefinitions('Academic Year Settings', $settingDefs);
    }
    private function autoCreationDefinitions(string $prefix, string $noun, string $title, string $labelPrefix, array $levelIds): array
    {
        $only = "Only one of the four options can be on. Only applies when Automatic {$title} Creation is on.";

        return [
            [
                'key' => $prefix . 'enabled',
                'label' => "Automatic {$title} Creation",
                'data_type' => 'boolean',
                'default_value' => false,
                'description' => "When on, creating one of the {$noun} also creates it for other specialty levels, as chosen below.",
            ],
            [
                'key' => $prefix . 'levels',
                'label' => $labelPrefix === '' ? 'Applicable Academic Levels' : "Applicable Academic Levels for " . trim($labelPrefix),
                'data_type' => 'json',
                'default_value' => $levelIds,
                'description' => "Only the selected levels receive automatically created {$noun}. The level a record is created for always receives it. Only applies when Automatic {$title} Creation is on.",
            ],
            [
                'key' => $prefix . 'across_levels',
                'label' => "{$labelPrefix}Across All Levels",
                'data_type' => 'boolean',
                'default_value' => false,
                'description' => "Creates {$noun} for every specialty in the school at the applicable levels, whatever the specialty or department. {$only}",
            ],
            [
                'key' => $prefix . 'across_specialty',
                'label' => "{$labelPrefix}Across the Same Specialty",
                'data_type' => 'boolean',
                'default_value' => false,
                'description' => "Creates {$noun} for the other applicable levels of the same specialty, in any department. {$only}",
            ],
            [
                'key' => $prefix . 'across_department_levels',
                'label' => "{$labelPrefix}Across All Levels in the Department",
                'data_type' => 'boolean',
                'default_value' => false,
                'description' => "Creates {$noun} for every specialty in the same department at the applicable levels. {$only}",
            ],
            [
                'key' => $prefix . 'across_department_specialty',
                'label' => "{$labelPrefix}Across the Same Specialty in the Department",
                'data_type' => 'boolean',
                'default_value' => true,
                'description' => "Creates {$noun} for the other applicable levels of the same specialty in the same department. {$only}",
            ],
            [
                'key' => $prefix . 'require_students',
                'label' => $labelPrefix === '' ? 'Only Include Specialties with Enrolled Students' : "{$labelPrefix}Only for Specialties with Enrolled Students",
                'data_type' => 'boolean',
                'default_value' => false,
                'description' => "When on, {$noun} are only created automatically for specialty levels with at least one enrolled student. The level a record is created for always receives it. Only applies when Automatic {$title} Creation is on.",
            ],
        ];
    }

    /**
     * Names are unique. When a definition takes over a name still held by
     * another key (one being retired), that one is renamed first; it is
     * removed with the other undefined settings at the end of the run.
     */
    private function freeName(string $name, string $key): void
    {
        SettingDefination::where('name', $name)
            ->where('key', '!=', $key)
            ->get()
            ->each(fn (SettingDefination $holder) => $holder->update(['name' => "{$holder->name} ({$holder->key})"]));
    }

    private function seedDefinitions(string $categoryName, array $settingDefs): void
    {
        // Recorded before the category check so a missing category never
        // gets its existing settings deleted as "undefined".
        array_push($this->definedKeys, ...array_column($settingDefs, 'key'));

        $settingCategory = SettingCategory::where('name', $categoryName)->first();

        if (!$settingCategory) {
            return;
        }

        foreach ($settingDefs as $settingDef) {
            $this->freeName($settingDef['label'], $settingDef['key']);
            SettingDefination::updateOrCreate(
                ['key' => $settingDef['key']],
                [
                    'name' => $settingDef['label'],
                    'data_type' => $settingDef['data_type'],
                    'default_value' => $settingDef['default_value'],
                    'description' => $settingDef['description'] ?? null,
                    'setting_category_id' => $settingCategory->id,
                ]
            );
        }
    }
}
