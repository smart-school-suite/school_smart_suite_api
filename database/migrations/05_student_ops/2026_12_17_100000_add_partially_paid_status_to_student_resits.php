<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Resit fees can be paid in parts, as the student app already shows (amount
 * paid and balance from the transactions). The status follows the
 * transactions: unpaid, partially_paid, or paid once they cover the fee.
 *
 * Existing rows are re-graded from their transactions: before this change a
 * payment either left the status untouched (the reverse path wrote to a
 * column that does not exist) or marked the resit paid whatever was paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('student_resits')) {
            return;
        }

        Schema::table('student_resits', function (Blueprint $table) {
            $table->enum('payment_status', ['unpaid', 'partially_paid', 'paid'])->default('unpaid')->change();
        });

        if (!Schema::hasTable('resit_fee_transactions')) {
            return;
        }

        $paid = '(select coalesce(sum(t.amount), 0) from resit_fee_transactions t where t.resitfee_id = student_resits.id)';
        DB::table('student_resits')->whereRaw("{$paid} <= 0")->update(['payment_status' => 'unpaid']);
        DB::table('student_resits')->whereRaw("{$paid} > 0 and {$paid} < fee")->update(['payment_status' => 'partially_paid']);
        DB::table('student_resits')->whereRaw("{$paid} > 0 and {$paid} >= fee")->update(['payment_status' => 'paid']);
    }

    public function down(): void
    {
        if (!Schema::hasTable('student_resits')) {
            return;
        }

        DB::table('student_resits')->where('payment_status', 'partially_paid')->update(['payment_status' => 'unpaid']);

        Schema::table('student_resits', function (Blueprint $table) {
            $table->enum('payment_status', ['unpaid', 'paid'])->default('unpaid')->change();
        });
    }
};
