<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The migrations created "app_admin" while the model read "edumanage_admin".
 * Both now use "sss_admins".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_admin') && ! Schema::hasTable('sss_admins')) {
            Schema::rename('app_admin', 'sss_admins');
        }

        // No migration made this table, but a server may have been given one by
        // hand. Its admins are copied; the old table stays as it is.
        if (Schema::hasTable('edumanage_admin')) {
            $columns = array_flip(Schema::getColumnListing('sss_admins'));
            foreach (DB::table('edumanage_admin')->get() as $admin) {
                if (DB::table('sss_admins')->where('id', $admin->id)->orWhere('email', $admin->email)->exists()) {
                    continue;
                }
                $row = array_intersect_key((array) $admin, $columns);
                $row['phone_number'] ??= '';
                DB::table('sss_admins')->insert($row);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sss_admins') && ! Schema::hasTable('app_admin')) {
            Schema::rename('sss_admins', 'app_admin');
        }
    }
};
