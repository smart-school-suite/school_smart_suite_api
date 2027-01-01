<?php

use App\Models\Student\StudentTransferRequest;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A school's request to move one of its students to another branch, of the
 * same school or another one. The receiving branch approves it (choosing the
 * student's placement, which performs the transfer) or rejects it; the
 * sending branch can cancel it while it is pending.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('student_transfer_requests')) {
            return;
        }

        try {
            Schema::create('student_transfer_requests', function (Blueprint $table) {
                $table->string('id')->primary();
                $table->string('student_id');
                // The enrolment the student is to leave: the request is void once it is no longer current.
                $table->string('from_enrollment_id');
                $table->string('from_school_branch_id');
                $table->string('to_school_branch_id');
                $table->enum('status', StudentTransferRequest::STATUSES)->default(StudentTransferRequest::PENDING);
                // Why the student is moving, from the sending school.
                $table->text('reason')->nullable();
                // Why the receiving school rejected it, or why the sending school cancelled it.
                $table->text('decision_note')->nullable();
                $table->string('requested_by')->nullable();
                $table->string('decided_by')->nullable();
                $table->timestamp('decided_at')->nullable();
                // The enrolment opened in the receiving branch on approval.
                $table->string('to_enrollment_id')->nullable();
                $table->timestamps();

                // The student while this request is pending, else null. Unique: one pending request per student.
                $table->string('pending_student_id')->nullable()->virtualAs(
                    "case when status = '" . StudentTransferRequest::PENDING . "' then student_id end"
                );

                $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
                $table->foreign('from_enrollment_id')->references('id')->on('student_enrollments')->cascadeOnDelete();
                $table->foreign('from_school_branch_id')->references('id')->on('school_branches')->cascadeOnDelete();
                $table->foreign('to_school_branch_id')->references('id')->on('school_branches')->cascadeOnDelete();
                $table->foreign('to_enrollment_id')->references('id')->on('student_enrollments')->nullOnDelete();

                $table->unique('pending_student_id', 'student_transfer_requests_one_pending');
                $table->index(['to_school_branch_id', 'status', 'created_at'], 'student_transfer_requests_incoming_index');
                $table->index(['from_school_branch_id', 'status', 'created_at'], 'student_transfer_requests_outgoing_index');
                $table->index(['student_id', 'created_at'], 'student_transfer_requests_student_index');
            });
        } catch (Throwable $e) {
            // MySQL adds foreign keys after creating the table: drop a half-made one so a rerun recreates it.
            Schema::dropIfExists('student_transfer_requests');
            throw $e;
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('student_transfer_requests');
    }
};
