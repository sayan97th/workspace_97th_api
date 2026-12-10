<?php

use App\Models\BoardColumn;
use App\Models\BoardGroup;
use App\Models\BoardItem;
use App\Models\BoardItemView;
use App\Models\BoardView;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use Illuminate\Support\Facades\DB;

// The item drawer header and tab bar. The header shows the item name as the
// API returns it (the frontend only folds blank lines on screen), and the tab
// bar lists the views the board added after Updates, Activity Log and Files.
// `drawerTabsBoard()` comes from BoardActivityLogFeedTest.php.

/** A board with one view, one group and a Status column. */
function drawerTabsBoard(): array
{
    $workspace = Workspace::factory()->create();
    $board = WorkspaceNavigationItem::factory()->create(['workspace_id' => $workspace->id, 'type' => WorkspaceNavigationItem::TYPE_LEAF, 'parent_id' => null, 'label' => 'Testing']);
    $view = BoardView::factory()->create(['board_id' => $board->id, 'is_primary' => true]);
    $group = BoardGroup::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'name' => 'To do', 'accent_color' => '#2783c5']);
    $status = BoardColumn::factory()->create([
        'board_id' => $board->id,
        'board_view_id' => $view->id,
        'type' => BoardColumn::TYPE_STATUS,
        'label' => 'Status',
        'scope' => BoardColumn::SCOPE_ITEM,
        'config' => ['options' => [['id' => 'done', 'label' => 'Done', 'color' => '#60943f']]],
    ]);

    return [$board, $view, $group, $status];
}

function drawerTabsFeed(User $user, WorkspaceNavigationItem $board, string $query = ''): array
{
    return test()->actingAs($user, 'api')->getJson("/api/boards/{$board->id}/activity-log/feed{$query}")->assertOk()->json();
}

function addWorkspaceViewer(int $workspace_id): User
{
    $viewer = User::factory()->create();
    DB::table('workspace_user')->insert(['workspace_id' => $workspace_id, 'user_id' => $viewer->id, 'role' => 'viewer', 'created_at' => now(), 'updated_at' => now()]);

    return $viewer;
}

/* ── Item name shown in the header ── */

test('an item name keeps its line breaks, blank lines included, when created', function () {
    [$board, , $group] = drawerTabsBoard();
    $user = User::factory()->create();
    $name = "Browser width bug (specifically for People)\n\nTesting";

    $item_id = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items", ['group_id' => $group->id, 'name' => $name])
        ->assertCreated()
        ->assertJsonPath('item.name', $name)
        ->json('item.id');

    expect(BoardItem::find($item_id)->name)->toBe($name);
    $this->actingAs($user, 'api')->getJson("/api/boards/{$board->id}/items/{$item_id}")->assertOk()->assertJsonPath('name', $name);
});

test('renaming an item keeps its line breaks and is recorded in the Activity Log', function () {
    [$board, , $group] = drawerTabsBoard();
    $user = User::factory()->create();
    $item_id = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items", ['group_id' => $group->id, 'name' => 'Draft'])->assertCreated()->json('item.id');
    $this->travel(1)->seconds();

    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/{$item_id}", ['name' => "First line\nSecond line"])
        ->assertOk()
        ->assertJsonPath('item.name', "First line\nSecond line");

    $feed = drawerTabsFeed($user, $board, "?item_id={$item_id}");
    expect(collect($feed['data'])->contains(fn (array $entry) => ($entry['new_value']['text'] ?? null) === "First line\nSecond line"))->toBeTrue();
});

test('an item name longer than 255 characters is rejected', function () {
    [$board, , $group] = drawerTabsBoard();
    $user = User::factory()->create();
    $item_id = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items", ['group_id' => $group->id, 'name' => 'Task'])->assertCreated()->json('item.id');

    $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items", ['group_id' => $group->id, 'name' => str_repeat('a', 256)])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/{$item_id}", ['name' => str_repeat('a', 256)])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/{$item_id}", ['name' => str_repeat('a', 255)])->assertOk();
});

test('an item of another board can not be read through this board', function () {
    [$board, , $group] = drawerTabsBoard();
    [$other_board] = drawerTabsBoard();
    $user = User::factory()->create();
    $item_id = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items", ['group_id' => $group->id, 'name' => 'Task'])->assertCreated()->json('item.id');

    $this->actingAs($user, 'api')->getJson("/api/boards/{$other_board->id}/items/{$item_id}")->assertNotFound();
});

/* ── Tabs added with "Add view" ── */

test('a view added without a label gets its default tab name', function (string $kind, string $label) {
    [$board] = drawerTabsBoard();
    $user = User::factory()->create();

    $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/item-views", ['kind' => $kind, 'label' => '   '])
        ->assertCreated()
        ->assertJsonPath('data.kind', $kind)
        ->assertJsonPath('data.label', $label);
})->with([
    'item card' => ['item_card', 'Item Card'],
    'item description' => ['item_description', 'Item description'],
    'file gallery' => ['file_gallery', 'File gallery'],
    'info boxes' => ['info_boxes', 'Info Boxes'],
    'dependencies' => ['dependencies', 'Dependencies'],
    'automations' => ['automations', 'Automations'],
]);

test('a tab label is trimmed and limited to 80 characters', function () {
    [$board] = drawerTabsBoard();
    $user = User::factory()->create();

    $view_id = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/item-views", ['kind' => 'item_card', 'label' => '  Details  '])
        ->assertCreated()
        ->assertJsonPath('data.label', 'Details')
        ->json('data.id');

    $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/item-views", ['kind' => 'item_card', 'label' => str_repeat('a', 81)])->assertUnprocessable()->assertJsonValidationErrors('label');
    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/item-views/{$view_id}", ['label' => str_repeat('a', 81)])->assertUnprocessable()->assertJsonValidationErrors('label');
    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/item-views/{$view_id}", ['label' => ''])->assertUnprocessable()->assertJsonValidationErrors('label');
    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/item-views/{$view_id}", ['label' => '  Specs  '])->assertOk()->assertJsonPath('data.label', 'Specs');
});

test('a new tab always lands at the end of the row, even after one was removed', function () {
    [$board] = drawerTabsBoard();
    $user = User::factory()->create();

    $first = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/item-views", ['kind' => 'item_card'])->assertCreated()->json('data');
    $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/item-views", ['kind' => 'file_gallery'])->assertCreated();
    $this->actingAs($user, 'api')->deleteJson("/api/boards/{$board->id}/item-views/{$first['id']}")->assertOk();
    $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/item-views", ['kind' => 'automations'])->assertCreated();

    $views = $this->actingAs($user, 'api')->getJson("/api/boards/{$board->id}/item-views")->assertOk()->json('data');
    expect(array_column($views, 'kind'))->toBe(['file_gallery', 'automations'])
        ->and($views[0]['position'])->toBeLessThan($views[1]['position']);
});

test('a board holds at most the maximum number of tabs', function () {
    [$board] = drawerTabsBoard();
    $user = User::factory()->create();
    foreach (range(1, BoardItemView::MAX_PER_BOARD) as $position) {
        BoardItemView::create(['board_id' => $board->id, 'kind' => 'item_card', 'label' => "View {$position}", 'position' => $position]);
    }

    $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/item-views", ['kind' => 'item_card'])->assertUnprocessable()->assertJsonValidationErrors('kind');
    expect(BoardItemView::where('board_id', $board->id)->count())->toBe(BoardItemView::MAX_PER_BOARD);
});

test('each board only lists its own tabs', function () {
    [$board] = drawerTabsBoard();
    [$other_board] = drawerTabsBoard();
    $user = User::factory()->create();
    BoardItemView::create(['board_id' => $other_board->id, 'kind' => 'item_card', 'label' => 'Elsewhere', 'position' => 1]);
    BoardItemView::create(['board_id' => $board->id, 'kind' => 'file_gallery', 'label' => 'Here', 'position' => 1]);

    $views = $this->actingAs($user, 'api')->getJson("/api/boards/{$board->id}/item-views")->assertOk()->json('data');
    expect(array_column($views, 'label'))->toBe(['Here']);
});

test('a workspace viewer can not rename or remove a tab', function () {
    [$board] = drawerTabsBoard();
    $viewer = addWorkspaceViewer($board->workspace_id);
    $view = BoardItemView::create(['board_id' => $board->id, 'kind' => 'item_card', 'label' => 'Item Card', 'position' => 1]);

    $this->actingAs($viewer, 'api')->patchJson("/api/boards/{$board->id}/item-views/{$view->id}", ['label' => 'Mine'])->assertForbidden();
    $this->actingAs($viewer, 'api')->deleteJson("/api/boards/{$board->id}/item-views/{$view->id}")->assertForbidden();

    expect($view->fresh()->label)->toBe('Item Card');
});

test('the tab endpoints need a signed in user', function () {
    [$board] = drawerTabsBoard();

    $this->getJson("/api/boards/{$board->id}/item-views")->assertUnauthorized();
    $this->postJson("/api/boards/{$board->id}/item-views", ['kind' => 'item_card'])->assertUnauthorized();
});
