<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row for each case of a run: the checks with the expected and the actual value of each scored
     * field, the answer of the model, the tokens, and the duration. A failed case is the start of the next
     * change of the instructions, so the row keeps what the model wrote.
     */
    public function up(): void
    {
        Schema::create('eval_case_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('eval_run_id')->constrained();
            $table->string('case_id');
            $table->string('status');
            $table->json('checks')->nullable();
            $table->json('answer')->nullable();
            $table->string('failure_reason')->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('input_tokens');
            $table->unsignedInteger('output_tokens');
            $table->unsignedInteger('duration_ms');
            $table->timestamps();

            $table->unique(['eval_run_id', 'case_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('eval_case_results');
    }
};
