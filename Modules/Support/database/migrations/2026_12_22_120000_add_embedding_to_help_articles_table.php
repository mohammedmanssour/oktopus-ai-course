<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The embedding of each help article, next to its text (ADR 0032). The column needs the PostgreSQL extension
     * pgvector. The number of dimensions is a part of the type: the database refuses a vector of a different
     * length. It is the number of the configuration of Module 10, Lesson 2, written here as a number: a change of
     * the dimensions is a new migration and a new embedding of each article, not an edit of this file.
     *
     * The model and the content hash of the article are stored with the vector, because a vector is true for one
     * text and one model only. The HNSW index uses the cosine distance, the distance of the search.
     */
    public function up(): void
    {
        Schema::ensureVectorExtensionExists();

        Schema::table('help_articles', function (Blueprint $table) {
            $table->vector('embedding', 1024)->nullable();
            $table->string('embedding_model')->nullable();
            $table->char('embedded_hash', 64)->nullable();
            $table->timestamp('embedded_at')->nullable();
            $table->vectorIndex('embedding');
        });
    }

    /**
     * Reverse the migrations. PostgreSQL drops the HNSW index with its column. The extension stays: a different
     * table can use it.
     */
    public function down(): void
    {
        Schema::table('help_articles', function (Blueprint $table) {
            $table->dropColumn(['embedding', 'embedding_model', 'embedded_hash', 'embedded_at']);
        });
    }
};
