<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * event_authors and event_invitee point at their user through
 * actorable_id / actorable_type. Older databases named these
 * authorable_* (event_authors) and audienceable_* (event_invitee), and on
 * some of them the rename in 2026_10_30_180357_update_school_event_table
 * never happened, so creating an event failed with
 * "Unknown column 'actorable_id' in 'INSERT INTO'".
 *
 * For each table this renames the old column when it is there (keeping the
 * existing rows' values), adds the column when there is nothing to rename,
 * and leaves tables that already have actorable_* untouched.
 */
return new class extends Migration
{
    private const OLD_PREFIX = [
        'event_authors' => 'authorable',
        'event_invitee' => 'audienceable',
    ];

    public function up(): void
    {
        foreach (self::OLD_PREFIX as $tableName => $oldPrefix) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            foreach (['id', 'type'] as $suffix) {
                $column = "actorable_{$suffix}";
                $oldColumn = "{$oldPrefix}_{$suffix}";

                if (Schema::hasColumn($tableName, $column)) {
                    continue;
                }

                Schema::table($tableName, function (Blueprint $table) use ($tableName, $column, $oldColumn) {
                    if (Schema::hasColumn($tableName, $oldColumn)) {
                        $table->renameColumn($oldColumn, $column);
                    } else {
                        // uuid for ids like the fresh schema; string for the morph type
                        str_ends_with($column, '_id')
                            ? $table->uuid($column)->nullable()
                            : $table->string($column)->nullable();
                    }
                });
            }
        }

        if (Schema::hasTable('event_invitee')
            && Schema::hasColumn('event_invitee', 'event_id')
            && Schema::hasColumn('event_invitee', 'actorable_id')
            && Schema::hasColumn('event_invitee', 'actorable_type')) {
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
