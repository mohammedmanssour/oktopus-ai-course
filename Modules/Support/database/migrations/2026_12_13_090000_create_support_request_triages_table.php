<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row for each triage that the model wrote for a support request. A second triage of the same
     * support request adds a row, and the last row is the current triage. Each row has what is necessary to
     * find its cause and its cost later: the model, the tokens that the AI provider counted, and the version
     * of the instructions.
     */
    public function up(): void
    {
        Schema::create('support_request_triages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('support_request_id')->constrained();
            $table->string('category');
            $table->string('priority');
            $table->string('language');
            $table->text('summary');
            $table->boolean('is_safety_report');
            $table->json('amounts');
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
        Schema::dropIfExists('support_request_triages');
    }
};
