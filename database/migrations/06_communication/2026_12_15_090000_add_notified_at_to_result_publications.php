<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the candidates were told their results are out. Set once, by
 * DueStudentNotifications, so each publication is announced once.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['exam_result_publications', 'resit_result_publications'] as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'notified_at')) {
                Schema::table($table, function (Blueprint $table) {
                    $table->timestamp('notified_at')->nullable()->after('published_at');
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['exam_result_publications', 'resit_result_publications'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'notified_at')) {
                Schema::table($table, fn (Blueprint $table) => $table->dropColumn('notified_at'));
            }
        }
    }
};
