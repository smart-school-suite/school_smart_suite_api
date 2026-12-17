<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Registration fees can be paid in parts and belong to an academic year.
 *
 * - status gains partially_paid. Statuses are re-graded from the
 *   transactions: before this change any payment marked the fee paid.
 *   A fee written off as bad debt with nothing paid stays bad debt.
 * - school_academic_year_id: the academic year the student was admitted or
 *   promoted into. Existing rows take the academic year of their specialty
 *   that contains the fee's creation date, else the student's current year
 *   when it is for the same specialty.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('registration_fees')) {
            return;
        }

        Schema::table('registration_fees', function (Blueprint $table) {
            $table->enum('status', ['not paid', 'partially_paid', 'paid', 'bad debt'])->default('not paid')->change();
        });

        if (!Schema::hasColumn('registration_fees', 'school_academic_year_id')) {
            Schema::table('registration_fees', function (Blueprint $table) {
                $table->string('school_academic_year_id')->nullable()->after('specialty_id');
                $table->foreign('school_academic_year_id')
                    ->references('id')
                    ->on('school_academic_years')
                    ->nullOnDelete();
            });
        }

        $this->backfillAcademicYears();
        $this->regradeStatuses();
    }

    public function down(): void
    {
        if (!Schema::hasTable('registration_fees')) {
            return;
        }

        if (Schema::hasColumn('registration_fees', 'school_academic_year_id')) {
            Schema::table('registration_fees', function (Blueprint $table) {
                $table->dropForeign(['school_academic_year_id']);
                $table->dropColumn('school_academic_year_id');
            });
        }

        DB::table('registration_fees')->where('status', 'partially_paid')->update(['status' => 'not paid']);

        Schema::table('registration_fees', function (Blueprint $table) {
            $table->enum('status', ['paid', 'not paid', 'bad debt'])->default('not paid')->change();
        });
    }

    private function backfillAcademicYears(): void
    {
        if (!Schema::hasTable('school_academic_years')) {
            return;
        }

        DB::table('registration_fees')
            ->whereNull('school_academic_year_id')
            ->orderBy('id')
            ->chunk(500, function ($fees) {
                foreach ($fees as $fee) {
                    $date = substr((string) ($fee->created_at ?? now()), 0, 10);
                    $yearId = DB::table('school_academic_years')
                        ->where('specialty_id', $fee->specialty_id)
                        ->where('school_branch_id', $fee->school_branch_id)
                        ->whereDate('start_date', '<=', $date)
                        ->whereDate('end_date', '>=', $date)
                        ->orderByDesc('start_date')
                        ->value('id');

                    if (!$yearId && Schema::hasColumn('students', 'school_academic_year_id')) {
                        $yearId = DB::table('students')
                            ->join('school_academic_years', 'school_academic_years.id', '=', 'students.school_academic_year_id')
                            ->where('students.id', $fee->student_id)
                            ->where('school_academic_years.specialty_id', $fee->specialty_id)
                            ->value('school_academic_years.id');
                    }

                    if ($yearId) {
                        DB::table('registration_fees')->where('id', $fee->id)->update(['school_academic_year_id' => $yearId]);
                    }
                }
            });
    }

    private function regradeStatuses(): void
    {
        if (!Schema::hasTable('registration_fee_transactions')) {
            return;
        }

        $paid = '(select coalesce(sum(t.amount), 0) from registration_fee_transactions t where t.registrationfee_id = registration_fees.id)';
        DB::table('registration_fees')->where('status', '!=', 'bad debt')->whereRaw("{$paid} <= 0")->update(['status' => 'not paid']);
        DB::table('registration_fees')->whereRaw("{$paid} > 0 and {$paid} < amount")->update(['status' => 'partially_paid']);
        DB::table('registration_fees')->whereRaw("{$paid} > 0 and {$paid} >= amount")->update(['status' => 'paid']);
    }
};
