<?php

namespace App\Services\Board;

use Illuminate\Support\Facades\DB;

/**
 * A cheap fingerprint of everything a board holds: its items, their values, its columns and
 * its tables (groups). For each one: how many rows, the newest change and the newest id, so an
 * add, an edit and a delete (soft deleted items included) all give a new fingerprint.
 *
 * Four aggregate queries on indexed columns, about 150 ms on a 30,000 item board: far less than
 * reading the board, so data built from a board (widget data, chart previews) can be reused
 * while the fingerprint stays the same.
 */
class BoardDataFingerprint
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function forBoard(int $board_id): array
    {
        return [
            (array) DB::table('board_items')
                ->where('board_id', $board_id)
                ->selectRaw('count(*) as total, count(deleted_at) as deleted, max(updated_at) as last_change, max(id) as last_id')
                ->first(),
            (array) DB::table('board_item_values')
                ->join('board_items', 'board_items.id', '=', 'board_item_values.item_id')
                ->where('board_items.board_id', $board_id)
                ->selectRaw('count(*) as total, max(board_item_values.updated_at) as last_change, max(board_item_values.id) as last_id')
                ->first(),
            (array) DB::table('board_columns')
                ->where('board_id', $board_id)
                ->selectRaw('count(*) as total, max(updated_at) as last_change, max(id) as last_id')
                ->first(),
            (array) DB::table('board_groups')
                ->where('board_id', $board_id)
                ->selectRaw('count(*) as total, max(updated_at) as last_change, max(id) as last_id')
                ->first(),
        ];
    }

    /**
     * One short hash of any parts (fingerprints, settings, ids).
     *
     * @param  array<int|string, mixed>  $parts
     */
    public static function hash(array $parts): string
    {
        return hash('xxh128', json_encode($parts, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
