<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A draft announcement may be saved before its label is chosen, so the
     * label may be empty until it is published. Publishing still requires one.
     *
     * MariaDB cannot MODIFY a column that is part of a foreign key, so the FK
     * is dropped first and added back afterward.
     */
    public function up(): void
    {
        if (!Schema::hasColumn('announcements', 'label_id')) {
            return;
        }

        Schema::table('announcements', function (Blueprint $table) {
            $table->dropForeign(['label_id']);
        });

        Schema::table('announcements', function (Blueprint $table) {
            $table->string('label_id')->nullable()->change();
        });

        Schema::table('announcements', function (Blueprint $table) {
            $table->foreign('label_id')->references('id')->on('labels')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('announcements', 'label_id')) {
            return;
        }

        Schema::table('announcements', function (Blueprint $table) {
            $table->dropForeign(['label_id']);
        });

        Schema::table('announcements', function (Blueprint $table) {
            $table->string('label_id')->nullable(false)->change();
        });

        Schema::table('announcements', function (Blueprint $table) {
            $table->foreign('label_id')->references('id')->on('labels')->onDelete('cascade');
        });
    }
};
