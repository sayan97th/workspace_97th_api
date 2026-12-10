<?php

use App\Models\BoardActivityLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;

// The item drawer reads one item's history through `activity-log?item_id=`, served by the
// indexed `item_id` column instead of a JSON scan of the whole board log.

test('new entries copy meta.item_id into the indexed item_id column', function () {
    [$board] = activityLogBoard();

    $entry = BoardActivityLog::create(['board_id' => $board->id, 'action' => BoardActivityLog::ACTION_ITEM_CREATED, 'description' => 'Created "Task"', 'meta' => ['item_id' => 42]]);
    $board_entry = BoardActivityLog::create(['board_id' => $board->id, 'action' => BoardActivityLog::ACTION_RENAMED, 'description' => 'Renamed the board']);

    expect($entry->fresh()->item_id)->toBe(42)
        ->and($board_entry->fresh()->item_id)->toBeNull();
});

test('item_id narrows the activity log to that item only', function () {
    [$board, , $group] = activityLogBoard();
    $user = User::factory()->create();

    $first_id = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items", ['group_id' => $group->id, 'name' => 'Write brief'])->assertCreated()->json('item.id');
    $second_id = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items", ['group_id' => $group->id, 'name' => 'Review brief'])->assertCreated()->json('item.id');

    $response = $this->actingAs($user, 'api')->getJson("/api/boards/{$board->id}/activity-log?item_id={$second_id}")->assertOk();

    expect($response->json('data'))->toHaveCount(1)
        ->and($response->json('data.0.meta.item_id'))->toBe($second_id)
        ->and($response->json('meta.total'))->toBe(1)
        ->and($first_id)->not->toBe($second_id);
});

test('the migration backfills item_id on entries logged before the column existed', function () {
    [$board] = activityLogBoard();
    $legacy_id = DB::table('board_activity_logs')->insertGetId([
        'board_id' => $board->id,
        'action' => BoardActivityLog::ACTION_ITEM_CREATED,
        'description' => 'Created "Old task"',
        'meta' => json_encode(['item_id' => 7]),
        'created_at' => now(),
    ]);

    $migration = require database_path('migrations/2026_12_09_100001_add_item_id_to_board_activity_logs_table.php');
    (new ReflectionMethod($migration, 'backfillItemIds'))->invoke($migration);

    expect(BoardActivityLog::find($legacy_id)->item_id)->toBe(7);
});
