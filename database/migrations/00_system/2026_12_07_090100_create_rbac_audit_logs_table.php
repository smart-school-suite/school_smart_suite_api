<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who changed which role or administrator's access, when, and how.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('rbac_audit_logs')) {
            return;
        }

        Schema::create('rbac_audit_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('school_branch_id')->nullable();
            $table->string('action');
            $table->string('actor_type')->nullable();
            $table->string('actor_id')->nullable();
            $table->string('subject_type');
            $table->string('subject_id');
            $table->json('changes')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['school_branch_id', 'created_at'], 'rbac_audit_branch_created_idx');
            $table->index(['subject_type', 'subject_id'], 'rbac_audit_subject_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rbac_audit_logs');
    }
};
