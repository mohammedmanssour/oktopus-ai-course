<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The cost of a run in USD, from the prices of the day of the run. Null for a run stored before the column
     * existed: an unknown cost is not a cost of zero.
     */
    public function up(): void
    {
        Schema::table('eval_runs', function (Blueprint $table) {
            $table->decimal('cost_usd', 10, 6)->nullable()->after('output_tokens');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('eval_runs', function (Blueprint $table) {
            $table->dropColumn('cost_usd');
        });
    }
};
