<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The id of the run of the agent that answered the case, and its steps. `ai:context:show` prints the steps of
     * that run. Null for a case without an answer, and for a case stored before the columns existed.
     */
    public function up(): void
    {
        Schema::table('eval_case_results', function (Blueprint $table) {
            $table->uuid('invocation_id')->nullable()->after('error');
            $table->unsignedSmallInteger('steps')->nullable()->after('invocation_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('eval_case_results', function (Blueprint $table) {
            $table->dropColumn(['invocation_id', 'steps']);
        });
    }
};
