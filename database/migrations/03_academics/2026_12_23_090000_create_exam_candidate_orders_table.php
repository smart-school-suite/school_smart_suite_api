<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The order an exam's candidates are seated in its halls.
     *
     * exam_candidate_orders holds how the order was made (alphabetically or
     * at random) and when; exam_candidate_order_entries holds each
     * candidate's place in it. A paper's halls are filled in this order up to
     * the number of candidates the scheduler gave each hall, so the order
     * stays valid when the exam's timetable is generated again.
     */
    public function up(): void
    {
        Schema::create('exam_candidate_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('exam_id', 64)->unique();
            $table->foreign('exam_id')->references('id')->on('exams')->cascadeOnDelete();
            $table->string('school_branch_id', 64)->index();
            $table->foreign('school_branch_id')->references('id')->on('school_branches');
            $table->string('method', 20);
            $table->unsignedInteger('candidate_count')->default(0);
            $table->timestamps();
        });

        Schema::create('exam_candidate_order_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('exam_id', 64)->index();
            $table->foreign('exam_id')->references('id')->on('exams')->cascadeOnDelete();
            $table->string('candidate_id', 64);
            $table->foreign('candidate_id')->references('id')->on('exam_candidates')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('school_branch_id', 64)->index();
            $table->timestamps();

            $table->unique(['exam_id', 'candidate_id']);
            $table->index(['exam_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_candidate_order_entries');
        Schema::dropIfExists('exam_candidate_orders');
    }
};
