<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * `recheck_trigger`: the run only continues while the column that set the automation off still
     * holds the value it changed to ("When Status changes to Done, wait 3 seconds, move the item"),
     * and a newer change of that column cancels it right away.
     */
    public function up(): void
    {
        Schema::table('board_automation_delayed_runs', function (Blueprint $table) {
            $table->boolean('recheck_trigger')->default(false)->after('recheck_conditions');
            $table->index(['board_item_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('board_automation_delayed_runs', function (Blueprint $table) {
            $table->dropIndex(['board_item_id', 'status']);
            $table->dropColumn('recheck_trigger');
        });
    }
};
