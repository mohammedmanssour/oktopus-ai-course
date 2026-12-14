<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The cost of one case in USD, from the tokens of its answer and the prices of the day of the run. Null for
     * a case stored before the column existed.
     */
    public function up(): void
    {
        Schema::table('eval_case_results', function (Blueprint $table) {
            $table->decimal('cost_usd', 10, 6)->nullable()->after('output_tokens');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('eval_case_results', function (Blueprint $table) {
            $table->dropColumn('cost_usd');
        });
    }
};
