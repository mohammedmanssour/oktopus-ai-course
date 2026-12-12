<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row for each draft answer that the model wrote for a support request: the admin who asked for it,
     * the text, and what is necessary to find its cause and its cost later: the model, the tokens that the
     * AI provider counted, and the version of the instructions.
     */
    public function up(): void
    {
        Schema::create('support_request_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('support_request_id')->constrained();
            $table->foreignId('admin_id')->constrained('users');
            $table->text('text');
            $table->boolean('is_complete');
            $table->string('model');
            $table->unsignedInteger('input_tokens');
            $table->unsignedInteger('output_tokens');
            $table->string('instructions_version', 8);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('support_request_drafts');
    }
};
