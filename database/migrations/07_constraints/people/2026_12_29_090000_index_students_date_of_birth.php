<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * students.DOB is required for new students (the create form and the import
 * validate it); the column stays nullable because students added before it
 * was required have none, and no date can be made up for them.
 *
 * Every student query is scoped to a school branch, so the index leads with
 * school_branch_id: it serves a branch's students by date of birth (age
 * ranges, ordering, "born between") without scanning the branch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->index(['school_branch_id', 'DOB'], 'students_branch_dob_index');
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropIndex('students_branch_dob_index');
        });
    }
};
