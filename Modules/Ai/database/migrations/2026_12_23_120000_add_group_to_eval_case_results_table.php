<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The group of the case in its dataset, such as `answered`: ai:eval:show gives the score of each group of a stored
     * run. Null for a case of a dataset with no groups, and for a case stored before the column existed.
     */
    public function up(): void
    {
        Schema::table('eval_case_results', function (Blueprint $table) {
            $table->string('group', 32)->nullable()->after('case_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('eval_case_results', function (Blueprint $table) {
            $table->dropColumn('group');
        });
    }
};
