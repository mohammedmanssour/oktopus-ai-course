<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The time from the start of a case to the first text of the answer, for an eval that reads the answer as a
     * stream. Null for an eval that gets the whole answer at once, for an answer without text, and for a case
     * stored before the column existed.
     */
    public function up(): void
    {
        Schema::table('eval_case_results', function (Blueprint $table) {
            $table->unsignedInteger('first_text_ms')->nullable()->after('duration_ms');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('eval_case_results', function (Blueprint $table) {
            $table->dropColumn('first_text_ms');
        });
    }
};
