<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A student activation is bought for one school academic year and ends with
 * it, so every student usage records the year it was redeemed for.
 *
 * - activation_code_usages.school_academic_year_id: the year (null for
 *   teachers). The foreign key restricts deletes, so a year that accounts
 *   were activated for can never be removed.
 * - A code is redeemed once: unique activation_code_id.
 * - A student is activated at most once per academic year: unique
 *   (actorable_type, actorable_id, school_academic_year_id). Teachers have no
 *   year (null), which unique indexes do not compare.
 *
 * Existing student usages are linked to the student's academic year whose
 * dates contain the activation date, when there is one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activation_code_usages', function (Blueprint $table) {
            $table->string('school_academic_year_id')->nullable()->after('activation_code_id');
            $table->foreign('school_academic_year_id', 'activation_usages_school_year_fk')
                ->references('id')
                ->on('school_academic_years')
                ->restrictOnDelete();
        });

        $this->backfill();

        // Older data could hold the same code twice; the index is only added
        // when it is clean, so the migration never fails on a live database.
        $duplicateCodes = DB::table('activation_code_usages')
            ->select('activation_code_id')
            ->groupBy('activation_code_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists();
        if (!$duplicateCodes) {
            Schema::table('activation_code_usages', function (Blueprint $table) {
                $table->unique('activation_code_id', 'activation_usages_code_unique');
            });
        }

        $duplicateYears = DB::table('activation_code_usages')
            ->whereNotNull('school_academic_year_id')
            ->select('actorable_type', 'actorable_id', 'school_academic_year_id')
            ->groupBy('actorable_type', 'actorable_id', 'school_academic_year_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists();
        if (!$duplicateYears) {
            Schema::table('activation_code_usages', function (Blueprint $table) {
                $table->unique(['actorable_type', 'actorable_id', 'school_academic_year_id'], 'activation_usages_actor_year_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::table('activation_code_usages', function (Blueprint $table) {
            if ($this->hasIndex('activation_usages_actor_year_unique')) {
                $table->dropUnique('activation_usages_actor_year_unique');
            }
            if ($this->hasIndex('activation_usages_code_unique')) {
                $table->dropUnique('activation_usages_code_unique');
            }
            $table->dropForeign('activation_usages_school_year_fk');
            $table->dropColumn('school_academic_year_id');
        });
    }

    private function backfill(): void
    {
        $studentType = 'App\\Models\\Student';
        DB::table('activation_code_usages')
            ->where('actorable_type', $studentType)
            ->orderBy('id')
            ->chunk(200, function ($usages) {
                $students = DB::table('students')
                    ->whereIn('id', $usages->pluck('actorable_id'))
                    ->get(['id', 'specialty_id', 'school_branch_id'])
                    ->keyBy('id');
                $seen = [];
                foreach ($usages as $usage) {
                    $student = $students->get($usage->actorable_id);
                    if (!$student) {
                        continue;
                    }
                    $day = substr((string) $usage->activated_at, 0, 10);
                    $yearId = DB::table('school_academic_years')
                        ->where('school_branch_id', $student->school_branch_id)
                        ->where('specialty_id', $student->specialty_id)
                        ->whereDate('start_date', '<=', $day)
                        ->whereDate('end_date', '>=', $day)
                        ->value('id');
                    $key = "{$usage->actorable_id}|{$yearId}";
                    if ($yearId && !isset($seen[$key])) {
                        $seen[$key] = true;
                        DB::table('activation_code_usages')->where('id', $usage->id)->update(['school_academic_year_id' => $yearId]);
                    }
                }
            });
    }

    private function hasIndex(string $name): bool
    {
        return collect(Schema::getIndexes('activation_code_usages'))->contains(fn ($index) => $index['name'] === $name);
    }
};
