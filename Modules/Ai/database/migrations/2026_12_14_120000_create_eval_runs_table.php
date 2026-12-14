<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row for each run of an eval: what was measured (the eval, the version of the instructions, the
     * version of the dataset, the model), the scores, the tokens, and the duration. The scores are a JSON
     * object with the correct and the scored count of each field, so one table serves each eval.
     */
    public function up(): void
    {
        Schema::create('eval_runs', function (Blueprint $table) {
            $table->id();
            $table->string('eval');
            $table->string('note')->nullable();
            $table->string('status');
            $table->string('model');
            $table->string('instructions_version', 8);
            $table->string('dataset_version', 8);
            $table->unsignedSmallInteger('cases');
            $table->unsignedSmallInteger('answered');
            $table->unsignedSmallInteger('passed');
            $table->unsignedSmallInteger('not_valid');
            $table->unsignedSmallInteger('errors');
            $table->json('scores');
            $table->unsignedInteger('input_tokens');
            $table->unsignedInteger('output_tokens');
            $table->unsignedInteger('duration_ms');
            $table->timestamps();

            $table->index(['eval', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('eval_runs');
    }
};
