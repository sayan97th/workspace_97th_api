<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The item drawer reads one item's history (`GET activity-log?item_id=`). Filtering on
 * `meta->item_id` scanned every log row of the board, slow on boards with 30,000+ items:
 * the id now lives in its own indexed column, filled from `meta.item_id`.
 */
return new class extends Migration
{
    /** Rows backfilled per statement, so a large table never holds one long lock. */
    private const BACKFILL_BATCH_SIZE = 10000;

    public function up(): void
    {
        Schema::table('board_activity_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('item_id')->nullable()->after('board_id');
            $table->index(['board_id', 'item_id', 'created_at'], 'board_activity_logs_board_item_created_index');
        });

        $this->backfillItemIds();
    }

    public function down(): void
    {
        Schema::table('board_activity_logs', function (Blueprint $table) {
            $table->dropIndex('board_activity_logs_board_item_created_index');
            $table->dropColumn('item_id');
        });
    }

    private function backfillItemIds(): void
    {
        $max_id = (int) DB::table('board_activity_logs')->max('id');
        if ($max_id === 0) {
            return;
        }

        $item_id_expression = DB::getDriverName() === 'sqlite'
            ? "CAST(json_extract(meta, '$.item_id') AS INTEGER)"
            : "CAST(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.item_id')) AS UNSIGNED)";

        for ($start_id = 1; $start_id <= $max_id; $start_id += self::BACKFILL_BATCH_SIZE) {
            DB::table('board_activity_logs')
                ->whereBetween('id', [$start_id, $start_id + self::BACKFILL_BATCH_SIZE - 1])
                ->whereNotNull('meta->item_id')
                ->update(['item_id' => DB::raw($item_id_expression)]);
        }
    }
};
