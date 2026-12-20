<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The summaries of the old turns of a conversation (ADR 0023). A conversation can have more than one row: each
     * row covers the turns from 1 to `through_turn`, and the row with the highest `through_turn` is the summary that
     * the next turn reads. `conversation_id` has no foreign key: Oktopus stores no conversation before Module 9.
     */
    public function up(): void
    {
        Schema::create('conversation_summaries', function (Blueprint $table) {
            $table->id();
            $table->uuid('conversation_id')->index();
            $table->unsignedSmallInteger('through_turn');
            $table->json('summary');
            $table->string('model');
            $table->string('instructions_version', 8);
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('conversation_summaries');
    }
};
