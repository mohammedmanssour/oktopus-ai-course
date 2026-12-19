<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The channel and the task of the run of each step (ADR 0020). Together they select the tool set of an agent, so
     * a report can give the cost of each tool set. Null for an agent that has no channel or no task, such as the
     * triage agent.
     */
    public function up(): void
    {
        Schema::table('context_steps', function (Blueprint $table) {
            $table->string('channel')->nullable()->after('user_id');
            $table->string('task')->nullable()->after('channel');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('context_steps', function (Blueprint $table) {
            $table->dropColumn(['channel', 'task']);
        });
    }
};
