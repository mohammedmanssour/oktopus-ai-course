<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The payments of a trip are read by `trip_id`: the payments of one trip, the paid state of a trip, and the
     * payments of the trips of a user (LookupPayments). PostgreSQL does not index a foreign key by itself, so each
     * of these queries read the whole table. The index has `id` second, so the newest payments of a trip come from
     * the index in their sequence.
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->index(['trip_id', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['trip_id', 'id']);
        });
    }
};
