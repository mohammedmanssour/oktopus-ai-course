<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The input tokens that the AI provider read from the prompt cache and wrote to it, for a run and for each case
     * (ADR 0025). They are parts of input_tokens, and the cost uses their prices. Null for a run stored before the
     * columns existed, and for an AI provider that reports no cache counts.
     */
    public function up(): void
    {
        foreach (['eval_runs', 'eval_case_results'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedInteger('cache_read_tokens')->nullable()->after('output_tokens');
                $table->unsignedInteger('cache_write_tokens')->nullable()->after('cache_read_tokens');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['eval_runs', 'eval_case_results'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn(['cache_read_tokens', 'cache_write_tokens']);
            });
        }
    }
};
