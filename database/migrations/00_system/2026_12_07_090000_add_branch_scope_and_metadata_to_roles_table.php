<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Roles belong to one school branch, unless SSS defines them (is_system).
 * Spatie still identifies a role by name and guard, so a branch role's
 * internal name carries the branch id; display_name is what people see.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            if (!Schema::hasColumn('roles', 'school_branch_id')) {
                $table->string('school_branch_id')->nullable()->index();
            }
            if (!Schema::hasColumn('roles', 'display_name')) {
                $table->string('display_name')->nullable();
            }
            if (!Schema::hasColumn('roles', 'description')) {
                $table->text('description')->nullable();
            }
            if (!Schema::hasColumn('roles', 'is_system')) {
                $table->boolean('is_system')->default(false);
            }
            if (!Schema::hasColumn('roles', 'created_by')) {
                $table->string('created_by')->nullable();
            }
            if (!Schema::hasColumn('roles', 'updated_by')) {
                $table->string('updated_by')->nullable();
            }
        });

        Schema::table('permission_categories', function (Blueprint $table) {
            if (!Schema::hasColumn('permission_categories', 'key')) {
                $table->string('key')->nullable()->unique();
            }
        });
    }

    public function down(): void
    {
        Schema::table('permission_categories', function (Blueprint $table) {
            if (Schema::hasColumn('permission_categories', 'key')) {
                $table->dropUnique(['key']);
                $table->dropColumn('key');
            }
        });

        Schema::table('roles', function (Blueprint $table) {
            if (Schema::hasColumn('roles', 'school_branch_id')) {
                $table->dropIndex(['school_branch_id']);
            }
            foreach (['school_branch_id', 'display_name', 'description', 'is_system', 'created_by', 'updated_by'] as $column) {
                if (Schema::hasColumn('roles', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
