<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The app of a stored conversation (ADR 0026): `user-app` or `driver-app`. The table is the table of the SDK
     * (config ai.conversations.tables.conversations). The column has no default and is not null, so the SDK cannot
     * write a conversation row on its own: each conversation comes from StartConversation, with its user and its app.
     */
    public function up(): void
    {
        Schema::table(config('ai.conversations.tables.conversations', 'agent_conversations'), function (Blueprint $table) {
            $table->string('channel')->after('participant_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table(config('ai.conversations.tables.conversations', 'agent_conversations'), function (Blueprint $table) {
            $table->dropColumn('channel');
        });
    }
};
