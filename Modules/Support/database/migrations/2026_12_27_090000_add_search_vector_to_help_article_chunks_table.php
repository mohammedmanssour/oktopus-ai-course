<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The words of a chunk for the keyword search (ADR 0050): the heading of its section with the weight B, and its
     * content with the weight D. PostgreSQL calculates the column for each row, also for the rows that exist now, and
     * again when a row changes. So it needs no backfill, no new ingestion, and no request to the embedding provider.
     *
     * The configuration `english` is written in the expression: a generated column permits only a function whose
     * result never changes, and to_tsvector() with no configuration reads a setting of the session.
     */
    public function up(): void
    {
        Schema::table('help_article_chunks', function (Blueprint $table) {
            $table->tsvector('search_vector')->storedAs("setweight(to_tsvector('english', coalesce(heading, '')), 'B') || setweight(to_tsvector('english', content), 'D')");
            $table->index('search_vector', algorithm: 'gin');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('help_article_chunks', function (Blueprint $table) {
            $table->dropColumn('search_vector');
        });
    }
};
