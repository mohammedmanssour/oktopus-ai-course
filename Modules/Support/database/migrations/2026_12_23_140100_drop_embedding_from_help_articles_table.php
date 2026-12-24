<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The vector of a whole help article goes (ADR 0037): the chunks of the article have the vectors now, in
     * `help_article_chunks`. One search has one index. PostgreSQL drops the HNSW index with its column.
     *
     * After this migration, no article is in the search until its chunks are written: run support:articles:import,
     * which puts one ingestion job for each article on the AI queue.
     */
    public function up(): void
    {
        Schema::table('help_articles', function (Blueprint $table) {
            $table->dropColumn(['embedding', 'embedding_model', 'embedded_hash', 'embedded_at']);
        });
    }

    /**
     * Reverse the migrations. The columns come back empty: the vectors of the articles are not kept.
     */
    public function down(): void
    {
        Schema::table('help_articles', function (Blueprint $table) {
            $table->vector('embedding', 1024)->nullable();
            $table->string('embedding_model')->nullable();
            $table->char('embedded_hash', 64)->nullable();
            $table->timestamp('embedded_at')->nullable();
            $table->vectorIndex('embedding');
        });
    }
};
