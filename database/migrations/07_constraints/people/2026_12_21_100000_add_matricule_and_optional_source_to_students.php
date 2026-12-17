<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - students.matricule: the school's own registration number, optional and
 *   unique within a school branch (unique indexes ignore nulls).
 * - students.student_source_id becomes optional: how a student heard of
 *   the school is not always known at admission. The foreign key is dropped
 *   and added back around the change so MySQL allows it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->string('matricule', 50)->nullable()->after('username');
            $table->unique(['school_branch_id', 'matricule'], 'students_branch_matricule_unique');
        });

        Schema::table('students', function (Blueprint $table) {
            $table->dropForeign(['student_source_id']);
        });
        Schema::table('students', function (Blueprint $table) {
            $table->string('student_source_id')->nullable()->change();
        });
        Schema::table('students', function (Blueprint $table) {
            $table->foreign('student_source_id')->references('id')->on('student_sources')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropUnique('students_branch_matricule_unique');
            $table->dropColumn('matricule');
        });
        // student_source_id stays nullable: students may already have no source.
    }
};
