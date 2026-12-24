<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The metadata of a chunk (ADR 0039): data about the chunk that is not its text. Each column has a reader.
     *
     * - `heading` and `anchor` are the heading of the section where the chunk starts, and its name in a link. A search
     *   result has them, so an app opens the section. Null for the text before the first heading.
     * - `section_position` is the place of that section in the article, from 0. Two chunks with one value came from one
     *   section.
     * - `chunker` is the name and the settings of the chunker (ChunkerVersion). A row from before this migration has an
     *   empty value: no search finds it, and support:articles:status names its article until the next ingestion.
     */
    public function up(): void
    {
        Schema::table('help_article_chunks', function (Blueprint $table) {
            $table->text('heading')->nullable();
            $table->text('anchor')->nullable();
            $table->unsignedInteger('section_position')->default(0);
            $table->string('chunker')->default('');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('help_article_chunks', function (Blueprint $table) {
            $table->dropColumn(['heading', 'anchor', 'section_position', 'chunker']);
        });
    }
};
