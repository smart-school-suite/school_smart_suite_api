<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A user's choices that differ from the default (everything on). A row
 * with category "*" covers the whole channel. Only "push" is a channel
 * today; in-app and Ably are always on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_preferences', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('notifiable_type');
            $table->string('notifiable_id');
            $table->string('school_branch_id')->nullable();
            $table->string('channel', 20)->default('push');
            $table->string('category', 40)->default('*');
            $table->boolean('enabled')->default(true);
            $table->timestamps();

            $table->unique(['notifiable_type', 'notifiable_id', 'channel', 'category'], 'notification_preferences_owner_unique');
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->index(['notifiable_type', 'notifiable_id', 'created_at'], 'notifications_owner_created_index');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex('notifications_owner_created_index');
            $table->dropIndex(['created_at']);
        });
        Schema::dropIfExists('notification_preferences');
    }
};
