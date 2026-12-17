<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A draft answer is a queued run now, so its row exists before its text. The row starts with the status
     * `pending` and no text, and the worker completes it or marks it failed with a reason. `invocation_id` is
     * the id that each broadcast event of the run has: the admin panel matches the events to the draft with it.
     *
     * The rows that exist are completed draft answers: the default gives them that status.
     */
    public function up(): void
    {
        Schema::table('support_request_drafts', function (Blueprint $table) {
            $table->string('status')->default('completed');
            $table->string('failure_reason')->nullable();
            $table->uuid('invocation_id')->nullable();

            $table->text('text')->nullable()->change();
            $table->boolean('is_complete')->nullable()->change();
            $table->string('model')->nullable()->change();
            $table->unsignedInteger('input_tokens')->nullable()->change();
            $table->unsignedInteger('output_tokens')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations. It fails while a pending or a failed draft exists, because that row has no text.
     */
    public function down(): void
    {
        Schema::table('support_request_drafts', function (Blueprint $table) {
            $table->dropColumn(['status', 'failure_reason', 'invocation_id']);

            $table->text('text')->nullable(false)->change();
            $table->boolean('is_complete')->nullable(false)->change();
            $table->string('model')->nullable(false)->change();
            $table->unsignedInteger('input_tokens')->nullable(false)->change();
            $table->unsignedInteger('output_tokens')->nullable(false)->change();
        });
    }
};
