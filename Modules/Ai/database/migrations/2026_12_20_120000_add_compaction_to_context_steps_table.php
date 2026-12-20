<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What CompactConversation removed from the history of each step (ADR 0023): the characters that the step did
     * not send, and the last turn that the conversation summary of the step covers. Zero and null for a step that
     * compaction did not change.
     */
    public function up(): void
    {
        Schema::table('context_steps', function (Blueprint $table) {
            $table->unsignedInteger('removed_characters')->default(0)->after('limited');
            $table->unsignedSmallInteger('summary_through_turn')->nullable()->after('removed_characters');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('context_steps', function (Blueprint $table) {
            $table->dropColumn(['removed_characters', 'summary_through_turn']);
        });
    }
};
