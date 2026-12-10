<?php

use App\Models\BoardActivityLog;
use App\Models\BoardItemView;
use App\Models\User;
use Illuminate\Support\Facades\DB;

// The item drawer: its Activity Log tab reads one item's history from the board feed
// (`item_id`), and "Add view" stores views shared by every item of the board.

test('item_id narrows the activity feed to one item, cell changes and events alike', function () {
    [$board, , $group, $status] = activityLogBoard();
    $user = User::factory()->create();
    $other = User::factory()->create();

    $first_id = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items", ['group_id' => $group->id, 'name' => 'Write brief'])->assertCreated()->json('item.id');
    $second_id = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items", ['group_id' => $group->id, 'name' => 'Review brief'])->assertCreated()->json('item.id');
    $this->travel(1)->seconds();
    $this->actingAs($other, 'api')->patchJson("/api/boards/{$board->id}/items/{$first_id}/values", ['values' => [(string) $status->id => 'done']])->assertOk();

    $feed = activityLogFeed($user, $board, "?item_id={$first_id}&with_facets=1");

    expect($feed['data'])->toHaveCount(2)
        ->and($feed['data'][0]['source'])->toBe('cell')
        ->and($feed['data'][0]['new_value']['text'])->toBe('Done')
        ->and($feed['data'][1]['action'])->toBe(BoardActivityLog::ACTION_ITEM_CREATED)
        ->and(collect($feed['data'])->pluck('item.id')->unique()->all())->toBe([$first_id])
        ->and(collect($feed['meta']['facets']['people'])->pluck('id')->sort()->values()->all())->toBe(collect([$user->id, $other->id])->sort()->values()->all());

    $second_feed = activityLogFeed($user, $board, "?item_id={$second_id}&with_facets=1");
    expect($second_feed['data'])->toHaveCount(1)
        ->and(collect($second_feed['meta']['facets']['people'])->pluck('id')->all())->toBe([$user->id]);
});

test('item_id combines with the other filters', function () {
    [$board, , $group, $status] = activityLogBoard();
    $user = User::factory()->create();
    $item_id = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items", ['group_id' => $group->id, 'name' => 'Task'])->assertCreated()->json('item.id');
    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/{$item_id}/values", ['values' => [(string) $status->id => 'working']])->assertOk();

    expect(activityLogFeed($user, $board, "?item_id={$item_id}&event_types[]=column_values")['data'])->toHaveCount(1)
        ->and(activityLogFeed($user, $board, "?item_id={$item_id}&event_types[]=item_created")['data'])->toHaveCount(1)
        ->and(activityLogFeed($user, $board, "?item_id={$item_id}&automation_only=1")['data'])->toHaveCount(0);
});

test('the item log export is named after the item', function () {
    [$board, , $group] = activityLogBoard();
    $user = User::factory()->create();
    $item_id = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items", ['group_id' => $group->id, 'name' => 'Hero banner'])->assertCreated()->json('item.id');

    $response = $this->actingAs($user, 'api')->get("/api/boards/{$board->id}/activity-log/export?item_id={$item_id}")->assertOk();

    expect($response->headers->get('content-disposition'))->toContain('hero-banner-activity-log');
});

test('item views can be added, listed in order, renamed and removed', function () {
    [$board] = activityLogBoard();
    $user = User::factory()->create();

    $card = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/item-views", ['kind' => 'item_card'])->assertCreated()->json('data');
    $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/item-views", ['kind' => 'file_gallery', 'label' => 'Designs'])->assertCreated();

    $views = $this->actingAs($user, 'api')->getJson("/api/boards/{$board->id}/item-views")->assertOk()->json('data');
    expect(array_column($views, 'label'))->toBe(['Item Card', 'Designs'])
        ->and(array_column($views, 'kind'))->toBe(['item_card', 'file_gallery']);

    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/item-views/{$card['id']}", ['label' => 'Details'])->assertOk()->assertJsonPath('data.label', 'Details');
    $this->actingAs($user, 'api')->deleteJson("/api/boards/{$board->id}/item-views/{$card['id']}")->assertOk();

    expect(BoardItemView::where('board_id', $board->id)->pluck('label')->all())->toBe(['Designs']);
});

test('an unknown view kind is rejected', function () {
    [$board] = activityLogBoard();
    $user = User::factory()->create();

    $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/item-views", ['kind' => 'spaceship'])->assertUnprocessable();
});

test('a view of another board can not be changed through this board', function () {
    [$board] = activityLogBoard();
    [$other_board] = activityLogBoard();
    $user = User::factory()->create();
    $view = BoardItemView::create(['board_id' => $other_board->id, 'kind' => 'item_card', 'label' => 'Item Card', 'position' => 1]);

    $this->actingAs($user, 'api')->deleteJson("/api/boards/{$board->id}/item-views/{$view->id}")->assertNotFound();
    expect(BoardItemView::find($view->id))->not->toBeNull();
});

test('a workspace viewer sees the item views but can not add one', function () {
    [$board] = activityLogBoard();
    $viewer = User::factory()->create();
    DB::table('workspace_user')->insert(['workspace_id' => $board->workspace_id, 'user_id' => $viewer->id, 'role' => 'viewer', 'created_at' => now(), 'updated_at' => now()]);
    BoardItemView::create(['board_id' => $board->id, 'kind' => 'item_card', 'label' => 'Item Card', 'position' => 1]);

    $this->actingAs($viewer, 'api')->getJson("/api/boards/{$board->id}/item-views")->assertOk()->assertJsonCount(1, 'data');
    $this->actingAs($viewer, 'api')->postJson("/api/boards/{$board->id}/item-views", ['kind' => 'item_card'])->assertForbidden();
});
