<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The order a resit exam's students are seated in its halls, as
     * exam_candidate_orders is for exams.
     *
     * resit_candidate_orders holds how the order was made (alphabetically or
     * at random) and when; resit_candidate_order_entries holds each resit
     * student's place in it. Each paper's halls are filled with the students
     * resitting that course, in this order, up to the number of candidates the
     * scheduler gave each hall.
     */
    public function up(): void
    {
        Schema::create('resit_candidate_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('resit_exam_id', 64)->unique();
            $table->foreign('resit_exam_id')->references('id')->on('resit_exams')->cascadeOnDelete();
            $table->string('school_branch_id', 64)->index();
            $table->foreign('school_branch_id')->references('id')->on('school_branches');
            $table->string('method', 20);
            $table->unsignedInteger('candidate_count')->default(0);
            $table->timestamps();
        });

        Schema::create('resit_candidate_order_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('resit_exam_id', 64)->index();
            $table->foreign('resit_exam_id')->references('id')->on('resit_exams')->cascadeOnDelete();
            $table->string('student_id', 64);
            $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('school_branch_id', 64)->index();
            $table->timestamps();

            $table->unique(['resit_exam_id', 'student_id']);
            $table->index(['resit_exam_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resit_candidate_order_entries');
        Schema::dropIfExists('resit_candidate_orders');
    }
};
