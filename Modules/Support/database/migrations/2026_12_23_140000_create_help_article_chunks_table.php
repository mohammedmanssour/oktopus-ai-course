<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row for each chunk of a help article (ADR 0037). A chunk is a part of the text of an article with its own
     * vector: the search finds chunks, and the prompt gets chunks. IngestHelpArticle writes the rows.
     *
     * - `position` is the place of the chunk in its article, from 0. An article has one chunk at each position.
     * - `audience` is a copy of the audience of the article, so the access filter and the vector search read one
     *   table.
     * - `article_hash` is the content hash of the article that the chunk came from. A chunk whose hash is not the
     *   hash of its article came from an older text.
     * - The vector has the dimensions of the configuration of the embedding model, written here as a number: a
     *   change of the dimensions is a new migration and a new ingestion of each article. The HNSW index uses the
     *   cosine distance, the distance of the search.
     *
     * A deleted article deletes its chunks: the foreign key does it in the same statement.
     */
    public function up(): void
    {
        Schema::ensureVectorExtensionExists();

        Schema::create('help_article_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('help_article_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->text('content');
            $table->string('audience')->index();
            $table->vector('embedding', 1024);
            $table->string('embedding_model');
            $table->char('article_hash', 64);
            $table->timestamps();

            $table->unique(['help_article_id', 'position']);
            $table->vectorIndex('embedding');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('help_article_chunks');
    }
};
