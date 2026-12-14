<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per (notification, device): whether the push went out. The
 * unique key is what stops a retried or repeated job from pushing twice.
 * No foreign keys: rows outlive devices that are removed, for monitoring.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_deliveries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('notification_id');
            $table->string('user_device_id');
            $table->string('notifiable_type');
            $table->string('notifiable_id');
            $table->string('school_branch_id')->nullable();
            $table->string('category', 40)->nullable();
            // pending, sending, sent, failed, invalid_token, skipped
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('provider_message_id')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->string('error_message')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['notification_id', 'user_device_id']);
            $table->index(['status', 'updated_at']);
            $table->index(['school_branch_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_deliveries');
    }
};
