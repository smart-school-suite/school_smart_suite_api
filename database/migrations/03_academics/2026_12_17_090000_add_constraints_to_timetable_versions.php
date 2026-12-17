<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each semester timetable version keeps the constraint settings it is
 * configured with (`constraints`, saved as the user edits them) and the
 * settings its current timetable was generated with (`generated_constraints`),
 * so the screen can say what produced the result shown.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('timetable_versions', function (Blueprint $table) {
            $table->json('constraints')->nullable()->after('scheduler_status');
            $table->json('generated_constraints')->nullable()->after('constraints');
        });
    }

    public function down(): void
    {
        Schema::table('timetable_versions', function (Blueprint $table) {
            $table->dropColumn(['constraints', 'generated_constraints']);
        });
    }
};
