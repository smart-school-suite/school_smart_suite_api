<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Push device registrations: what the apps send when they register a
 * token, and how sending to it went.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_devices', function (Blueprint $table) {
            $table->string('provider', 20)->default('fcm')->after('device_token');
            $table->string('device_id')->nullable()->after('provider');
            $table->string('device_name')->nullable()->after('platform');
            $table->string('device_model')->nullable()->after('device_name');
            $table->string('os_version', 50)->nullable()->after('device_model');
            $table->string('app_version', 50)->nullable()->after('os_version');
            $table->string('app_build', 50)->nullable()->after('app_version');
            $table->unsignedInteger('failure_count')->default(0)->after('last_used_at');
            $table->timestamp('last_failed_at')->nullable()->after('failure_count');
            $table->index(['devicesable_type', 'devicesable_id', 'device_id'], 'user_devices_owner_device_index');
        });
    }

    public function down(): void
    {
        Schema::table('user_devices', function (Blueprint $table) {
            $table->dropIndex('user_devices_owner_device_index');
            $table->dropColumn([
                'provider', 'device_id', 'device_name', 'device_model', 'os_version',
                'app_version', 'app_build', 'failure_count', 'last_failed_at',
            ]);
        });
    }
};
