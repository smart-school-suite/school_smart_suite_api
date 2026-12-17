<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Additional fees can be paid in parts. What a student has paid is the sum
 * of the fee's transactions (as for tuition fees); the status follows it:
 * unpaid, partially_paid, or paid once the transactions cover the amount.
 *
 * Existing fees are not re-graded: before this change any payment marked a
 * fee paid, so a paid fee whose transactions add up to less than its amount
 * was accepted as settled at the time. Those fees are only logged.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('additional_fees')) {
            return;
        }

        Schema::table('additional_fees', function (Blueprint $table) {
            $table->enum('status', ['paid', 'partially_paid', 'unpaid', 'due'])->default('unpaid')->change();
        });

        if (!Schema::hasTable('additional_fee_transactions') || !Schema::hasColumn('additional_fee_transactions', 'fee_id')) {
            return;
        }

        $underpaid = DB::table('additional_fees')
            ->where('status', 'paid')
            ->whereRaw('amount > (select coalesce(sum(t.amount), 0) from additional_fee_transactions t where t.fee_id = additional_fees.id)')
            ->count();

        if ($underpaid > 0) {
            Log::info("{$underpaid} additional fees are marked paid with transactions below their amount; left as paid.");
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('additional_fees')) {
            return;
        }

        DB::table('additional_fees')->where('status', 'partially_paid')->update(['status' => 'unpaid']);

        Schema::table('additional_fees', function (Blueprint $table) {
            $table->enum('status', ['paid', 'unpaid', 'due'])->default('unpaid')->change();
        });
    }
};
