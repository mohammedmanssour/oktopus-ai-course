<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row for each step of an agent, written by the context inspector (ADR 0018): the tokens and the time of
     * the step, the tools that the model had and the tools that it called, and the characters of each part of
     * the context. The row has sizes and names, and no text of a user, so each developer can read the table.
     */
    public function up(): void
    {
        Schema::create('context_steps', function (Blueprint $table) {
            $table->id();
            $table->uuid('invocation_id')->index();
            $table->unsignedSmallInteger('step');
            $table->string('agent');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('model');
            $table->boolean('is_final_step');
            $table->string('finish_reason')->nullable();
            $table->string('error')->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('cache_read_tokens')->nullable();
            $table->unsignedInteger('cache_write_tokens')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->json('tools_offered');
            $table->json('tool_calls');
            $table->json('sizes');
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('context_steps');
    }
};
