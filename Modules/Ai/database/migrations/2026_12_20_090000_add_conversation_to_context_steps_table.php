<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The conversation of the run of each step, and the number of its turn (ADR 0022). The rows of one conversation
     * have the same `conversation_id`, so a report can print a conversation turn by turn. Null for a run with no
     * conversation. `limited` marks a step that LimitContext ended at the context limit.
     */
    public function up(): void
    {
        Schema::table('context_steps', function (Blueprint $table) {
            $table->uuid('conversation_id')->nullable()->after('invocation_id')->index();
            $table->unsignedSmallInteger('turn')->nullable()->after('conversation_id');
            $table->boolean('limited')->default(false)->after('is_final_step');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('context_steps', function (Blueprint $table) {
            $table->dropColumn(['conversation_id', 'turn', 'limited']);
        });
    }
};
