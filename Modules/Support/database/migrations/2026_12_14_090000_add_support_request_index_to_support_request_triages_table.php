<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The list of the admin reads the current triage of each support request: the row with the highest id
     * for that support request. PostgreSQL makes no index for a foreign key, so without this index each read
     * scans all the triages.
     */
    public function up(): void
    {
        Schema::table('support_request_triages', function (Blueprint $table) {
            $table->index(['support_request_id', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('support_request_triages', function (Blueprint $table) {
            $table->dropIndex(['support_request_id', 'id']);
        });
    }
};
