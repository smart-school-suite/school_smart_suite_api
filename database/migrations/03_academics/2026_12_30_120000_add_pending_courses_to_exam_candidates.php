<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Teachers mark one course at a time, so a candidate can have some marks
     * and still miss others: how many courses. 0 for everyone marked before,
     * when all of a candidate's marks were always entered together.
     */
    public function up(): void
    {
        Schema::table('exam_candidates', function (Blueprint $table) {
            $table->unsignedSmallInteger('pending_courses')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('exam_candidates', function (Blueprint $table) {
            $table->dropColumn('pending_courses');
        });
    }
};
