<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Analytics events that must not be lost, until ClickHouse has them (App\AnalyticsEngine\Reliability\Outbox). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('analytics_outbox')) {
            return;
        }
        Schema::create('analytics_outbox', function (Blueprint $table) {
            // UUIDv7: grows with time, so inserts go to the end of the table.
            $table->uuid('event_id')->primary();
            $table->string('dataset', 40);
            $table->text('payload');
            $table->unsignedInteger('attempts')->default(0);
            // Unix times, as in the jobs table.
            $table->unsignedInteger('available_at')->index();
            $table->unsignedInteger('published_at')->nullable();
            $table->unsignedInteger('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analytics_outbox');
    }
};
