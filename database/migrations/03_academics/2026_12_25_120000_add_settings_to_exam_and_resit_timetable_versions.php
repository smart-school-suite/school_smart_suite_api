<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each exam and resit timetable version keeps its own constraint settings, as
 * semester timetable versions do: the settings being edited (`settings`) and
 * the ones its timetable was last generated with (`generated_settings`).
 */
return new class extends Migration
{
    private const TABLES = ['exam_timetable_versions', 'resit_timetable_versions'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->json('settings')->nullable();
                $table->json('generated_settings')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn(['settings', 'generated_settings']);
            });
        }
    }
};
