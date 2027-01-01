<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const OLD = 'App\\Models\\Edumanageadmin';
    private const NEW = 'App\\Models\\AppAdmin';

    /** Tables that store the class name of the app admin a row belongs to. */
    private const COLUMNS = [
        'personal_access_tokens' => 'tokenable_type',
        'otp' => 'actorable_type',
        'password_reset_tokens' => 'actorable_type',
        'model_has_roles' => 'model_type',
        'model_has_permissions' => 'model_type',
    ];

    /**
     * The Edumanageadmin model was renamed to AppAdmin. Without this, app
     * admins created before the rename lose their role and are signed out.
     */
    public function up(): void
    {
        $this->rename(self::OLD, self::NEW);
    }

    public function down(): void
    {
        $this->rename(self::NEW, self::OLD);
    }

    private function rename(string $from, string $to): void
    {
        foreach (self::COLUMNS as $table => $column) {
            DB::table($table)->where($column, $from)->update([$column => $to]);
        }
    }
};
