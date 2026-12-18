<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A triage can fail before a model answers: the AI provider was down for each try of the queued run. That
     * row has the reason, zero tokens, and no model, because no model answered.
     */
    public function up(): void
    {
        Schema::table('support_request_triages', function (Blueprint $table) {
            $table->string('model')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations. It fails while a triage without a model exists.
     */
    public function down(): void
    {
        Schema::table('support_request_triages', function (Blueprint $table) {
            $table->string('model')->nullable(false)->change();
        });
    }
};
