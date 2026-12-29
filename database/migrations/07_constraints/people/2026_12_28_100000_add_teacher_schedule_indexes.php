<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Where is this teacher busy, in any branch?" is asked every time a
 * timetable is generated, checked or activated. These indexes answer it from
 * the teacher, without reading the timetables of whole branches.
 */
return new class extends Migration
{
    /** table => [index name, columns] */
    private const INDEXES = [
        'timetable_slots' => ['timetable_slots_teacher_day_index', ['teacher_id', 'day_of_week']],
        'joint_course_slots' => ['joint_course_slots_teacher_day_index', ['teacher_id', 'day']],
        'exam_invigilators' => ['exam_invigilators_person_index', ['actorable_type', 'actorable_id']],
        'resit_invigilators' => ['resit_invigilators_person_index', ['actorable_type', 'actorable_id']],
        'activation_code_usages' => ['activation_code_usages_person_index', ['actorable_type', 'actorable_id', 'expires_at']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => [$name, $columns]) {
            if (!Schema::hasIndex($table, $name)) {
                Schema::table($table, fn(Blueprint $blueprint) => $blueprint->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => [$name]) {
            if (!Schema::hasIndex($table, $name)) {
                continue;
            }

            // MySQL may be using this index for the teacher_id foreign key, which then needs one of its own.
            if (in_array($table, ['timetable_slots', 'joint_course_slots'], true) && !Schema::hasIndex($table, ['teacher_id'])) {
                Schema::table($table, fn(Blueprint $blueprint) => $blueprint->index('teacher_id'));
            }
            Schema::table($table, fn(Blueprint $blueprint) => $blueprint->dropIndex($name));
        }
    }
};
