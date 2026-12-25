<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The SHA-256 hash of the text that the embedding model got: the context header and the content (ADR 0040). A new
     * chunk with the hash of a stored row takes the vector of that row, so only new text goes to the provider.
     *
     * A row from before this migration has null. support:articles:ingest then finds its article, and replaces the row.
     */
    public function up(): void
    {
        Schema::table('help_article_chunks', function (Blueprint $table) {
            $table->char('text_hash', 64)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('help_article_chunks', function (Blueprint $table) {
            $table->dropColumn('text_hash');
        });
    }
};
