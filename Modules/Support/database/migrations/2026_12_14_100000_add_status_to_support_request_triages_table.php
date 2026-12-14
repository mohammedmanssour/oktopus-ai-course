<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A triage run can fail: the model gave no answer that the app can use, also after a retry. The row of a
     * failed triage has the status `failed`, the reason, and the names of the fields that failed, and no
     * category, priority, language, summary, safety flag or amounts. Each row has the number of requests to
     * the AI provider, and its tokens are the sum of those requests.
     *
     * The rows that exist are completed triages from one request: the defaults give them that status.
     */
    public function up(): void
    {
        Schema::table('support_request_triages', function (Blueprint $table) {
            $table->string('status')->default('completed');
            $table->string('failure_reason')->nullable();
            $table->json('failed_fields')->nullable();
            $table->unsignedTinyInteger('attempts')->default(1);

            $table->string('category')->nullable()->change();
            $table->string('priority')->nullable()->change();
            $table->string('language')->nullable()->change();
            $table->text('summary')->nullable()->change();
            $table->boolean('is_safety_report')->nullable()->change();
            $table->json('amounts')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations. It fails while a failed triage exists, because that row has no category.
     */
    public function down(): void
    {
        Schema::table('support_request_triages', function (Blueprint $table) {
            $table->dropColumn(['status', 'failure_reason', 'failed_fields', 'attempts']);

            $table->string('category')->nullable(false)->change();
            $table->string('priority')->nullable(false)->change();
            $table->string('language')->nullable(false)->change();
            $table->text('summary')->nullable(false)->change();
            $table->boolean('is_safety_report')->nullable(false)->change();
            $table->json('amounts')->nullable(false)->change();
        });
    }
};
