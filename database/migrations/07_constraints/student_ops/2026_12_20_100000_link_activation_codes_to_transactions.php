<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every activation code records the purchase (school transaction) it was
 * bought in, so a transaction can list its codes and a code can show its
 * purchase.
 *
 * Existing codes are linked to the activation code purchase of the same
 * branch made in the same second: a purchase inserts its codes and its
 * transaction together.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activation_codes', function (Blueprint $table) {
            $table->string('school_transaction_id')->nullable()->after('activation_code_type_id');
            $table->foreign('school_transaction_id', 'activation_codes_transaction_fk')
                ->references('id')
                ->on('school_transactions')
                ->nullOnDelete();
        });

        $transactions = DB::table('school_transactions')
            ->where('type', 'activation_code_purchase')
            ->get(['id', 'school_branch_id', 'created_at']);

        foreach ($transactions as $transaction) {
            if (!$transaction->created_at) {
                continue;
            }
            DB::table('activation_codes')
                ->whereNull('school_transaction_id')
                ->where('school_branch_id', $transaction->school_branch_id)
                ->where('created_at', $transaction->created_at)
                ->update(['school_transaction_id' => $transaction->id]);
        }
    }

    public function down(): void
    {
        Schema::table('activation_codes', function (Blueprint $table) {
            $table->dropForeign('activation_codes_transaction_fk');
            $table->dropColumn('school_transaction_id');
        });
    }
};
