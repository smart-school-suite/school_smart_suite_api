<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_admin') && ! Schema::hasTable('sss_admins')) {
            Schema::rename('app_admin', 'sss_admins');
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sss_admins') && ! Schema::hasTable('app_admin')) {
            Schema::rename('sss_admins', 'app_admin');
        }
    }
};
