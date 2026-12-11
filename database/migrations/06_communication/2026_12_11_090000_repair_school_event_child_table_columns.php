<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Databases created before the migrations were reorganised can have
 * event_likes / event_authors / event_invitee without the event_id and
 * school_branch_id columns that 07_constraints/..._add_school_event_foreign_keys
 * adds on a fresh install (that file was already recorded as run, so it never
 * ran against these tables). Loading events then fails with
 * "Unknown column 'event_likes.event_id'".
 *
 * This adds whatever is missing and leaves complete tables untouched. The
 * columns are nullable here because existing rows have no value to fill in;
 * such rows belong to no event and are simply not counted.
 */
return new class extends Migration
{
    private const TABLES = ['event_likes', 'event_authors', 'event_invitee'];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            $missingEventId = ! Schema::hasColumn($tableName, 'event_id');
            $missingBranchId = ! Schema::hasColumn($tableName, 'school_branch_id');

            if ($missingEventId || $missingBranchId) {
                Schema::table($tableName, function (Blueprint $table) use ($missingEventId, $missingBranchId) {
                    if ($missingEventId) {
                        $table->uuid('event_id')->nullable()->index();
                        $table->foreign('event_id')->references('id')->on('school_events')->onDelete('cascade');
                    }
                    if ($missingBranchId) {
                        $table->uuid('school_branch_id')->nullable()->index();
                        $table->foreign('school_branch_id')->references('id')->on('school_branches')->onDelete('cascade');
                    }
                });
            }
        }

        if (Schema::hasTable('event_likes')
            && ! Schema::hasIndex('event_likes', 'event_likes_event_likeable_unique')) {
            Schema::table('event_likes', function (Blueprint $table) {
                $table->unique(['event_id', 'likeable_type', 'likeable_id'], 'event_likes_event_likeable_unique');
            });
        }

        if (Schema::hasTable('event_invitee')
            && Schema::hasColumn('event_invitee', 'actorable_type')
            && Schema::hasColumn('event_invitee', 'actorable_id')) {
            Schema::table('event_invitee', function (Blueprint $table) {
                if (! Schema::hasIndex('event_invitee', 'event_invitee_event_actor_idx')) {
                    $table->index(['event_id', 'actorable_type', 'actorable_id'], 'event_invitee_event_actor_idx');
                }
                if (! Schema::hasIndex('event_invitee', 'event_invitee_actor_idx')) {
                    $table->index(['actorable_type', 'actorable_id'], 'event_invitee_actor_idx');
                }
            });
        }
    }

    /**
     * A repair: rolling it back would only break the tables again.
     */
    public function down(): void
    {
    }
};
