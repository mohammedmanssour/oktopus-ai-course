<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A summary belongs to a stored conversation (ADR 0026), and goes with it: the foreign key deletes the summaries
     * and their notes with the conversation row.
     *
     * The column becomes a string of 36 characters, the type of the id of the SDK table: PostgreSQL refuses a key
     * between a uuid and a string. The summaries of Module 8 belong to conversations that a script held in memory.
     * No conversation row exists for them, and no turn can read them again, so the migration deletes them.
     */
    public function up(): void
    {
        $conversations = config('ai.conversations.tables.conversations', 'agent_conversations');

        Schema::table('conversation_summaries', function (Blueprint $table) {
            $table->string('conversation_id', 36)->change();
        });

        DB::table('conversation_summaries')->whereNotIn('conversation_id', DB::table($conversations)->select('id'))->delete();

        Schema::table('conversation_summaries', function (Blueprint $table) use ($conversations) {
            $table->foreign('conversation_id')->references('id')->on($conversations)->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations. The column stays a string: each id of the SDK is a UUID in that form, and PostgreSQL
     * does not cast a string column to a uuid without a USING clause. The deleted summaries do not come back.
     */
    public function down(): void
    {
        Schema::table('conversation_summaries', function (Blueprint $table) {
            $table->dropForeign(['conversation_id']);
        });
    }
};
