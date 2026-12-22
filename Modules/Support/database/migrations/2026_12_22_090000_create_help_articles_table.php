<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row for each help article: a text that states the rules of Oktopus for one audience. The rows come
     * from the files in `Modules/Support/resources/help-articles/`, and the command support:articles:import
     * writes them (ADR 0030). The slug is the name of the file. The content hash tells the import if a file
     * changed.
     */
    public function up(): void
    {
        Schema::create('help_articles', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('title');
            $table->string('audience')->index();
            $table->text('body');
            $table->char('content_hash', 64);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('help_articles');
    }
};
