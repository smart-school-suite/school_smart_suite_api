<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Drops the columns timetable_slots had before a slot belonged to a version:
 * specialty_id, school_semester_id, student_batch_id and level_id. The create
 * migration no longer defines them (the semester comes from the slot's
 * version), but databases built before that still have them as required
 * columns, so activating a version failed with "Field 'specialty_id' doesn't
 * have a default value".
 *
 * Each column is dropped with its foreign keys, and only where it exists, so
 * this is safe on every database.
 */
return new class extends Migration
{
    private const LEGACY_COLUMNS = ['specialty_id', 'school_semester_id', 'student_batch_id', 'level_id'];

    public function up(): void
    {
        if (!Schema::hasTable('timetable_slots')) {
            return;
        }

        foreach (self::LEGACY_COLUMNS as $column) {
            if (!Schema::hasColumn('timetable_slots', $column)) {
                continue;
            }

            foreach ($this->foreignKeysOn('timetable_slots', $column) as $foreignKey) {
                Schema::table('timetable_slots', fn(Blueprint $table) => $table->dropForeign($foreignKey));
            }

            Schema::table('timetable_slots', fn(Blueprint $table) => $table->dropColumn($column));
        }
    }

    public function down(): void
    {
        // Not restored: no code reads these columns, and fresh databases never had them.
    }

    /** Names of the foreign keys on a column, read from the database since old ones may not follow Laravel's naming. */
    private function foreignKeysOn(string $table, string $column): array
    {
        if (DB::getDriverName() !== 'mysql' && DB::getDriverName() !== 'mariadb') {
            return [];
        }

        return collect(DB::select(
            'SELECT CONSTRAINT_NAME AS name FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL',
            [$table, $column]
        ))->pluck('name')->unique()->values()->all();
    }
};
