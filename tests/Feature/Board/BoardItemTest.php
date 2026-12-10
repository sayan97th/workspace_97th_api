<?php

use App\Models\BoardColumn;
use App\Models\BoardGroup;
use App\Models\BoardView;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;

function createItemTestBoard(): array
{
    $workspace = Workspace::factory()->create();
    $board = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
    ]);
    $group = BoardGroup::factory()->create(['board_id' => $board->id]);

    return [$board, $group];
}

test('an item can be created with initial column values', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $column = BoardColumn::factory()->create(['board_id' => $board->id, 'type' => BoardColumn::TYPE_STATUS]);

    $response = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items", [
        'name' => 'Launch campaign',
        'group_id' => $group->id,
        'values' => [(string) $column->id => 'in_progress'],
    ]);

    $response->assertCreated()
        ->assertJsonPath('item.name', 'Launch campaign')
        ->assertJsonPath("item.values.{$column->id}", 'in_progress');
});

test('the items index search matches on item name and column values', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $notes_column = BoardColumn::factory()->create(['board_id' => $board->id, 'type' => BoardColumn::TYPE_TEXT]);

    $matching = $board->items()->create(['group_id' => $group->id, 'name' => 'Redesign homepage', 'position' => 0]);
    $board->items()->create(['group_id' => $group->id, 'name' => 'Unrelated task', 'position' => 1]);
    $value_match = $board->items()->create(['group_id' => $group->id, 'name' => 'Another task', 'position' => 2]);
    $value_match->values()->create(['column_id' => $notes_column->id, 'value' => 'mentions homepage in notes']);

    $response = $this->actingAs($user, 'api')->getJson("/api/boards/{$board->id}/items?search=homepage");

    $response->assertOk()->assertJsonCount(2, 'data');
    expect(collect($response->json('data'))->pluck('id'))
        ->toContain($matching->id, $value_match->id);
});

test('inline cell edits upsert a value and ignore columns from other boards', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $column = BoardColumn::factory()->create(['board_id' => $board->id, 'type' => BoardColumn::TYPE_TEXT]);
    $foreign_column = BoardColumn::factory()->create();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Task', 'position' => 0]);

    $response = $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/{$item->id}/values", [
        'values' => [
            (string) $column->id => 'updated text',
            (string) $foreign_column->id => 'should be ignored',
        ],
    ]);

    $response->assertOk()->assertJsonPath("item.values.{$column->id}", 'updated text');
    $this->assertDatabaseHas('board_item_values', ['item_id' => $item->id, 'column_id' => $column->id, 'value' => json_encode('updated text')]);
    $this->assertDatabaseMissing('board_item_values', ['item_id' => $item->id, 'column_id' => $foreign_column->id]);
});

test('an item detail response includes group and creator for the pulse drawer', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Task', 'position' => 0, 'created_by_id' => $user->id]);

    $this->actingAs($user, 'api')
        ->getJson("/api/boards/{$board->id}/items/{$item->id}")
        ->assertOk()
        ->assertJsonPath('group.id', $group->id)
        ->assertJsonPath('creator.id', $user->id);
});

test('the item resource exposes is_archived', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Task', 'position' => 0, 'is_archived' => true]);

    $this->actingAs($user, 'api')
        ->getJson("/api/boards/{$board->id}/items/{$item->id}")
        ->assertOk()
        ->assertJsonPath('is_archived', true);
});

test('an item can be created as a priority row', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items", [
        'name' => 'VIP request',
        'group_id' => $group->id,
        'is_priority' => true,
    ]);

    $response->assertCreated()->assertJsonPath('item.is_priority', true);
    $this->assertDatabaseHas('board_items', ['name' => 'VIP request', 'is_priority' => true]);
});

test('an item and a subitem can each be marked and unmarked as priority independently', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Task', 'position' => 0]);
    $subitem = $board->items()->create(['group_id' => $group->id, 'parent_id' => $item->id, 'name' => 'Subtask', 'position' => 0]);

    $this->actingAs($user, 'api')
        ->patchJson("/api/boards/{$board->id}/items/{$item->id}", ['is_priority' => true])
        ->assertOk()
        ->assertJsonPath('item.is_priority', true);
    expect($item->fresh()->is_priority)->toBeTrue();
    expect($subitem->fresh()->is_priority)->toBeFalse();

    $this->actingAs($user, 'api')
        ->patchJson("/api/boards/{$board->id}/items/{$subitem->id}", ['is_priority' => true])
        ->assertOk()
        ->assertJsonPath('item.is_priority', true);
    expect($subitem->fresh()->is_priority)->toBeTrue();

    $this->actingAs($user, 'api')
        ->patchJson("/api/boards/{$board->id}/items/{$item->id}", ['is_priority' => false])
        ->assertOk()
        ->assertJsonPath('item.is_priority', false);
    expect($item->fresh()->is_priority)->toBeFalse();
    expect($subitem->fresh()->is_priority)->toBeTrue();
});

test('a root item can be converted into a subitem of another item', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $future_parent = $board->items()->create(['group_id' => $group->id, 'name' => 'Parent', 'position' => 0]);
    $other_group = BoardGroup::factory()->create(['board_id' => $board->id, 'board_view_id' => $group->board_view_id]);
    $item = $board->items()->create(['group_id' => $other_group->id, 'name' => 'Now a subitem', 'position' => 0]);

    $response = $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/{$item->id}/parent", [
        'parent_id' => $future_parent->id,
    ]);

    $response->assertOk()
        ->assertJsonPath('item.parent_id', $future_parent->id)
        ->assertJsonPath('item.group_id', $group->id); // inherits the new parent's group
});

test('a subitem can be promoted back to a root item', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $parent = $board->items()->create(['group_id' => $group->id, 'name' => 'Parent', 'position' => 0]);
    $sub = $board->items()->create(['group_id' => $group->id, 'parent_id' => $parent->id, 'name' => 'Sub', 'position' => 0]);
    $target_group = BoardGroup::factory()->create(['board_id' => $board->id, 'board_view_id' => $group->board_view_id]);

    $response = $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/{$sub->id}/parent", [
        'parent_id' => null,
        'group_id' => $target_group->id,
    ]);

    $response->assertOk()
        ->assertJsonPath('item.parent_id', null)
        ->assertJsonPath('item.group_id', $target_group->id);
});

test('promoting a subitem to root without a group_id is rejected', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $parent = $board->items()->create(['group_id' => $group->id, 'name' => 'Parent', 'position' => 0]);
    $sub = $board->items()->create(['group_id' => $group->id, 'parent_id' => $parent->id, 'name' => 'Sub', 'position' => 0]);

    $this->actingAs($user, 'api')
        ->patchJson("/api/boards/{$board->id}/items/{$sub->id}/parent", ['parent_id' => null])
        ->assertUnprocessable();
});

test('an item cannot become its own parent', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Task', 'position' => 0]);

    $this->actingAs($user, 'api')
        ->patchJson("/api/boards/{$board->id}/items/{$item->id}/parent", ['parent_id' => $item->id])
        ->assertUnprocessable();
});

test('an item with its own subitems cannot be converted into a subitem (2-level cap)', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $future_parent = $board->items()->create(['group_id' => $group->id, 'name' => 'Parent', 'position' => 0]);
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Has subitems', 'position' => 1]);
    $board->items()->create(['group_id' => $group->id, 'parent_id' => $item->id, 'name' => 'Sub', 'position' => 0]);

    $this->actingAs($user, 'api')
        ->patchJson("/api/boards/{$board->id}/items/{$item->id}/parent", ['parent_id' => $future_parent->id])
        ->assertUnprocessable();
});

test('duplicating an item without subitems copies only the item itself', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Task', 'position' => 0]);
    $board->items()->create(['group_id' => $group->id, 'parent_id' => $item->id, 'name' => 'Sub', 'position' => 0]);

    $response = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items/duplicate", [
        'item_ids' => [$item->id],
        'with_subitems' => false,
    ]);

    $response->assertCreated()->assertJsonCount(0, 'items.0.children');
    $copy_id = $response->json('items.0.id');
    $this->assertDatabaseCount('board_items', 3); // original item + original sub + the copy (no copied sub)
    $this->assertDatabaseMissing('board_items', ['parent_id' => $copy_id]);
});

test('duplicating an item defaults to copying its subitems too', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Task', 'position' => 0]);
    $board->items()->create(['group_id' => $group->id, 'parent_id' => $item->id, 'name' => 'Sub', 'position' => 0]);

    $response = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items/duplicate", [
        'item_ids' => [$item->id],
    ]);

    $response->assertCreated()->assertJsonCount(1, 'items.0.children');
});

test('deleting an item soft-deletes it, excluding it from the index', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Task', 'position' => 0]);

    $this->actingAs($user, 'api')
        ->deleteJson("/api/boards/{$board->id}/items/{$item->id}")
        ->assertOk();

    $this->actingAs($user, 'api')
        ->getJson("/api/boards/{$board->id}/items")
        ->assertOk()
        ->assertJsonCount(0, 'data');
    $this->assertSoftDeleted('board_items', ['id' => $item->id]);
});

test('items are scoped per tab — an item is only returned for the tab its group belongs to', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $primary_tab = $group->boardView;
    $other_tab = BoardView::factory()->create(['board_id' => $board->id, 'is_primary' => false]);
    $other_group = BoardGroup::factory()->create(['board_id' => $board->id, 'board_view_id' => $other_tab->id]);

    $primary_item = $board->items()->create(['group_id' => $group->id, 'name' => 'Primary tab task', 'position' => 0]);
    $board->items()->create(['group_id' => $other_group->id, 'name' => 'Other tab task', 'position' => 0]);

    $this->actingAs($user, 'api')
        ->getJson("/api/boards/{$board->id}/items?view_id={$primary_tab->id}")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $primary_item->id);

    $this->actingAs($user, 'api')
        ->getJson("/api/boards/{$board->id}/items?view_id={$other_tab->id}")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Other tab task');
});

test('bulk duplicate copies name, description and values into the same group', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $column = BoardColumn::factory()->create(['board_id' => $board->id, 'board_view_id' => $group->board_view_id, 'type' => BoardColumn::TYPE_TEXT]);
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Task', 'description' => 'Notes', 'position' => 0]);
    $item->values()->create(['column_id' => $column->id, 'value' => 'hello']);

    $response = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items/duplicate", [
        'item_ids' => [$item->id],
    ]);

    $response->assertCreated()->assertJsonCount(1, 'items');
    $duplicate_id = $response->json('items.0.id');
    expect($duplicate_id)->not->toBe($item->id);
    $response->assertJsonPath('items.0.name', 'Task (copy)')
        ->assertJsonPath('items.0.group_id', $group->id)
        ->assertJsonPath("items.0.values.{$column->id}", 'hello');
    $this->assertDatabaseHas('board_items', ['id' => $duplicate_id, 'description' => 'Notes']);
});

test('bulk move updates the group of every given item', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $target_group = BoardGroup::factory()->create(['board_id' => $board->id, 'board_view_id' => $group->board_view_id]);
    $first = $board->items()->create(['group_id' => $group->id, 'name' => 'First', 'position' => 0]);
    $second = $board->items()->create(['group_id' => $group->id, 'name' => 'Second', 'position' => 1]);

    $response = $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/move", [
        'item_ids' => [$first->id, $second->id],
        'group_id' => $target_group->id,
    ]);

    $response->assertOk()->assertJsonCount(2, 'items');
    $this->assertDatabaseHas('board_items', ['id' => $first->id, 'group_id' => $target_group->id]);
    $this->assertDatabaseHas('board_items', ['id' => $second->id, 'group_id' => $target_group->id]);
});

test('bulk move rejects a target group from another board', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    [$other_board] = createItemTestBoard();
    $foreign_group = BoardGroup::factory()->create(['board_id' => $other_board->id]);
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Task', 'position' => 0]);

    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/move", [
        'item_ids' => [$item->id],
        'group_id' => $foreign_group->id,
    ])->assertInvalid(['group_id']);
});

test('bulk archive hides items from the index without soft-deleting them', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Task', 'position' => 0]);

    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/archive", [
        'item_ids' => [$item->id],
    ])->assertOk();

    $this->actingAs($user, 'api')
        ->getJson("/api/boards/{$board->id}/items")
        ->assertOk()->assertJsonCount(0, 'data');
    $this->assertDatabaseHas('board_items', ['id' => $item->id, 'is_archived' => true, 'deleted_at' => null]);
});

test('bulk delete soft-deletes every given item', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $first = $board->items()->create(['group_id' => $group->id, 'name' => 'First', 'position' => 0]);
    $second = $board->items()->create(['group_id' => $group->id, 'name' => 'Second', 'position' => 1]);

    $this->actingAs($user, 'api')->deleteJson("/api/boards/{$board->id}/items", [
        'item_ids' => [$first->id, $second->id],
    ])->assertOk();

    $this->assertSoftDeleted('board_items', ['id' => $first->id]);
    $this->assertSoftDeleted('board_items', ['id' => $second->id]);
});

test('bulk actions reject item ids from another board', function () {
    [$board] = createItemTestBoard();
    $user = User::factory()->create();
    [$other_board, $other_group] = createItemTestBoard();
    $foreign_item = $other_board->items()->create(['group_id' => $other_group->id, 'name' => 'Foreign', 'position' => 0]);

    $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items/duplicate", [
        'item_ids' => [$foreign_item->id],
    ])->assertInvalid(['item_ids.0']);
});

test('a subitem inherits its parent group and is excluded from the top-level index', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $other_group = BoardGroup::factory()->create(['board_id' => $board->id, 'board_view_id' => $group->board_view_id]);
    $parent = $board->items()->create(['group_id' => $other_group->id, 'name' => 'Parent', 'position' => 0]);

    $response = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items", [
        'name' => 'Subitem',
        'parent_id' => $parent->id,
    ]);

    $response->assertCreated()
        ->assertJsonPath('item.parent_id', $parent->id)
        ->assertJsonPath('item.group_id', $other_group->id);

    $index = $this->actingAs($user, 'api')->getJson("/api/boards/{$board->id}/items")->assertOk();
    $index->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $parent->id)
        ->assertJsonPath('data.0.subitem_count', 1)
        ->assertJsonCount(1, 'data.0.children')
        ->assertJsonPath('data.0.children.0.name', 'Subitem');
});

test('subitems nest to unlimited depth in the index response', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $root = $board->items()->create(['group_id' => $group->id, 'name' => 'Root', 'position' => 0]);
    $child = $board->items()->create(['group_id' => $group->id, 'parent_id' => $root->id, 'name' => 'Child', 'position' => 0]);
    $board->items()->create(['group_id' => $group->id, 'parent_id' => $child->id, 'name' => 'Grandchild', 'position' => 0]);

    $this->actingAs($user, 'api')
        ->getJson("/api/boards/{$board->id}/items")
        ->assertOk()
        ->assertJsonPath('data.0.children.0.name', 'Child')
        ->assertJsonPath('data.0.children.0.children.0.name', 'Grandchild');
});

test('creating a subitem requires the parent to belong to the same board', function () {
    [$board] = createItemTestBoard();
    $user = User::factory()->create();
    [$other_board, $other_group] = createItemTestBoard();
    $foreign_parent = $other_board->items()->create(['group_id' => $other_group->id, 'name' => 'Foreign', 'position' => 0]);

    $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items", [
        'name' => 'Subitem',
        'parent_id' => $foreign_parent->id,
    ])->assertInvalid(['parent_id']);
});

test('deleting a parent item cascades to its subitems', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $parent = $board->items()->create(['group_id' => $group->id, 'name' => 'Parent', 'position' => 0]);
    $child = $board->items()->create(['group_id' => $group->id, 'parent_id' => $parent->id, 'name' => 'Child', 'position' => 0]);

    $this->actingAs($user, 'api')
        ->deleteJson("/api/boards/{$board->id}/items/{$parent->id}")
        ->assertOk();

    $this->assertSoftDeleted('board_items', ['id' => $parent->id]);
    $this->assertSoftDeleted('board_items', ['id' => $child->id]);
});

test('bulk delete cascades to subitems of the given items', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $parent = $board->items()->create(['group_id' => $group->id, 'name' => 'Parent', 'position' => 0]);
    $child = $board->items()->create(['group_id' => $group->id, 'parent_id' => $parent->id, 'name' => 'Child', 'position' => 0]);

    $this->actingAs($user, 'api')->deleteJson("/api/boards/{$board->id}/items", [
        'item_ids' => [$parent->id],
    ])->assertOk();

    $this->assertSoftDeleted('board_items', ['id' => $parent->id]);
    $this->assertSoftDeleted('board_items', ['id' => $child->id]);
});

test('moving a parent item cascades its new group onto every subitem', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $target_group = BoardGroup::factory()->create(['board_id' => $board->id, 'board_view_id' => $group->board_view_id]);
    $parent = $board->items()->create(['group_id' => $group->id, 'name' => 'Parent', 'position' => 0]);
    $child = $board->items()->create(['group_id' => $group->id, 'parent_id' => $parent->id, 'name' => 'Child', 'position' => 0]);

    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/move", [
        'item_ids' => [$parent->id],
        'group_id' => $target_group->id,
    ])->assertOk();

    $this->assertDatabaseHas('board_items', ['id' => $parent->id, 'group_id' => $target_group->id]);
    $this->assertDatabaseHas('board_items', ['id' => $child->id, 'group_id' => $target_group->id]);
});

test('bulk duplicate deep-copies a parent item and its subitems', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $parent = $board->items()->create(['group_id' => $group->id, 'name' => 'Parent', 'position' => 0]);
    $board->items()->create(['group_id' => $group->id, 'parent_id' => $parent->id, 'name' => 'Child', 'position' => 0]);

    $response = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items/duplicate", [
        'item_ids' => [$parent->id],
    ]);

    $response->assertCreated()
        ->assertJsonPath('items.0.name', 'Parent (copy)')
        ->assertJsonCount(1, 'items.0.children')
        ->assertJsonPath('items.0.children.0.name', 'Child');
});

test('duplicating a single subitem keeps the copy nested under its original parent', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $parent = $board->items()->create(['group_id' => $group->id, 'name' => 'Parent', 'position' => 0]);
    $child = $board->items()->create(['group_id' => $group->id, 'parent_id' => $parent->id, 'name' => 'Child', 'position' => 0]);

    $response = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items/duplicate", [
        'item_ids' => [$child->id],
    ]);

    $duplicate_id = $response->assertCreated()->json('items.0.id');

    $this->assertDatabaseHas('board_items', [
        'id' => $duplicate_id,
        'parent_id' => $parent->id,
        'name' => 'Child (copy)',
    ]);
});

test('inline cell edits ignore a column that belongs to a different tab of the same board', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $column = BoardColumn::factory()->create(['board_id' => $board->id, 'board_view_id' => $group->board_view_id, 'type' => BoardColumn::TYPE_TEXT]);

    $other_tab = BoardView::factory()->create(['board_id' => $board->id, 'is_primary' => false]);
    $column_from_other_tab = BoardColumn::factory()->create(['board_id' => $board->id, 'board_view_id' => $other_tab->id, 'type' => BoardColumn::TYPE_TEXT]);

    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Task', 'position' => 0]);

    $response = $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/{$item->id}/values", [
        'values' => [
            (string) $column->id => 'updated text',
            (string) $column_from_other_tab->id => 'should be ignored',
        ],
    ]);

    $response->assertOk()->assertJsonPath("item.values.{$column->id}", 'updated text');
    $this->assertDatabaseMissing('board_item_values', ['item_id' => $item->id, 'column_id' => $column_from_other_tab->id]);
});

test('reorder resequences root items within the same table', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $first = $board->items()->create(['group_id' => $group->id, 'name' => 'First', 'position' => 0]);
    $second = $board->items()->create(['group_id' => $group->id, 'name' => 'Second', 'position' => 1]);
    $third = $board->items()->create(['group_id' => $group->id, 'name' => 'Third', 'position' => 2]);

    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/reorder", [
        'scope' => 'root',
        'moved_item_id' => $third->id,
        'target_group_id' => $group->id,
        'target_ordered_ids' => [$third->id, $first->id, $second->id],
    ])->assertOk()->assertJsonCount(3, 'items');

    $this->assertDatabaseHas('board_items', ['id' => $third->id, 'position' => 0]);
    $this->assertDatabaseHas('board_items', ['id' => $first->id, 'position' => 1]);
    $this->assertDatabaseHas('board_items', ['id' => $second->id, 'position' => 2]);
});

test('reorder moves a root item into a different table at an arbitrary position and resequences both tables', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $target_group = BoardGroup::factory()->create(['board_id' => $board->id, 'board_view_id' => $group->board_view_id]);
    $dragged = $board->items()->create(['group_id' => $group->id, 'name' => 'Dragged', 'position' => 0]);
    $remaining = $board->items()->create(['group_id' => $group->id, 'name' => 'Remaining', 'position' => 1]);
    $existing = $board->items()->create(['group_id' => $target_group->id, 'name' => 'Existing', 'position' => 0]);

    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/reorder", [
        'scope' => 'root',
        'moved_item_id' => $dragged->id,
        'target_group_id' => $target_group->id,
        'target_ordered_ids' => [$dragged->id, $existing->id],
        'source_group_id' => $group->id,
        'source_ordered_ids' => [$remaining->id],
    ])->assertOk();

    $this->assertDatabaseHas('board_items', ['id' => $dragged->id, 'group_id' => $target_group->id, 'position' => 0]);
    $this->assertDatabaseHas('board_items', ['id' => $existing->id, 'group_id' => $target_group->id, 'position' => 1]);
    $this->assertDatabaseHas('board_items', ['id' => $remaining->id, 'group_id' => $group->id, 'position' => 0]);
});

test('reorder moving a parent item across tables cascades the new group onto its subitems', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $target_group = BoardGroup::factory()->create(['board_id' => $board->id, 'board_view_id' => $group->board_view_id]);
    $parent = $board->items()->create(['group_id' => $group->id, 'name' => 'Parent', 'position' => 0]);
    $child = $board->items()->create(['group_id' => $group->id, 'parent_id' => $parent->id, 'name' => 'Child', 'position' => 0]);

    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/reorder", [
        'scope' => 'root',
        'moved_item_id' => $parent->id,
        'target_group_id' => $target_group->id,
        'target_ordered_ids' => [$parent->id],
    ])->assertOk();

    $this->assertDatabaseHas('board_items', ['id' => $parent->id, 'group_id' => $target_group->id]);
    $this->assertDatabaseHas('board_items', ['id' => $child->id, 'group_id' => $target_group->id]);
});

test('reorder resequences subitems within their shared parent', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $parent = $board->items()->create(['group_id' => $group->id, 'name' => 'Parent', 'position' => 0]);
    $first_child = $board->items()->create(['group_id' => $group->id, 'parent_id' => $parent->id, 'name' => 'First', 'position' => 0]);
    $second_child = $board->items()->create(['group_id' => $group->id, 'parent_id' => $parent->id, 'name' => 'Second', 'position' => 1]);

    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/reorder", [
        'scope' => 'subitem',
        'target_parent_id' => $parent->id,
        'target_ordered_ids' => [$second_child->id, $first_child->id],
    ])->assertOk();

    $this->assertDatabaseHas('board_items', ['id' => $second_child->id, 'position' => 0]);
    $this->assertDatabaseHas('board_items', ['id' => $first_child->id, 'position' => 1]);
});

test('reorder rejects an id that does not actually belong to the target table', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Task', 'position' => 0]);
    [$other_board, $other_group] = createItemTestBoard();
    $foreign_item = $other_board->items()->create(['group_id' => $other_group->id, 'name' => 'Foreign', 'position' => 0]);

    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/reorder", [
        'scope' => 'root',
        'moved_item_id' => $item->id,
        'target_group_id' => $group->id,
        'target_ordered_ids' => [$item->id, $foreign_item->id],
    ])->assertInvalid(['target_ordered_ids.1']);
});

test('reorder rejects a subitem id claimed under the wrong parent', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $parent = $board->items()->create(['group_id' => $group->id, 'name' => 'Parent', 'position' => 0]);
    $other_parent = $board->items()->create(['group_id' => $group->id, 'name' => 'Other parent', 'position' => 1]);
    $child = $board->items()->create(['group_id' => $group->id, 'parent_id' => $parent->id, 'name' => 'Child', 'position' => 0]);

    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/reorder", [
        'scope' => 'subitem',
        'target_parent_id' => $other_parent->id,
        'target_ordered_ids' => [$child->id],
    ])->assertInvalid(['target_ordered_ids.0']);
});

test('converting a root item into a subitem carries its values over to the matching subitem columns', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $item_notes = BoardColumn::factory()->create(['board_id' => $board->id, 'board_view_id' => $group->board_view_id, 'scope' => BoardColumn::SCOPE_ITEM, 'label' => 'Notes', 'type' => BoardColumn::TYPE_TEXT]);
    $item_only = BoardColumn::factory()->create(['board_id' => $board->id, 'board_view_id' => $group->board_view_id, 'scope' => BoardColumn::SCOPE_ITEM, 'label' => 'Budget', 'type' => BoardColumn::TYPE_NUMBER]);
    $sub_notes = BoardColumn::factory()->create(['board_id' => $board->id, 'board_view_id' => $group->board_view_id, 'scope' => BoardColumn::SCOPE_SUBITEM, 'label' => 'notes', 'type' => BoardColumn::TYPE_TEXT]);
    $parent = $board->items()->create(['group_id' => $group->id, 'name' => 'Parent', 'position' => 0]);
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Task', 'position' => 1]);
    $item->values()->create(['column_id' => $item_notes->id, 'value' => 'keep me']);
    $item->values()->create(['column_id' => $item_only->id, 'value' => 500]);

    $response = $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/{$item->id}/parent", ['parent_id' => $parent->id]);

    $response->assertOk()->assertJsonPath("item.values.{$sub_notes->id}", 'keep me');
    $this->assertDatabaseMissing('board_item_values', ['item_id' => $item->id, 'column_id' => $item_notes->id]);
    $this->assertDatabaseMissing('board_item_values', ['item_id' => $item->id, 'column_id' => $item_only->id]);
});

test('converting a row across the item and subitem boundary fills the subitem Item ID with the item id', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $sub_number = BoardColumn::factory()->create(['board_id' => $board->id, 'board_view_id' => $group->board_view_id, 'scope' => BoardColumn::SCOPE_SUBITEM, 'label' => 'ID', 'type' => BoardColumn::TYPE_AUTO_NUMBER]);
    $parent = $board->items()->create(['group_id' => $group->id, 'name' => 'Parent', 'position' => 0]);
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Task', 'position' => 1]);

    $response = $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/{$item->id}/parent", ['parent_id' => $parent->id]);

    $response->assertOk()->assertJsonPath("item.values.{$sub_number->id}", $item->id);
});

test('a subitem can be moved to a different parent item', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $first_parent = $board->items()->create(['group_id' => $group->id, 'name' => 'First', 'position' => 0]);
    $second_group = BoardGroup::factory()->create(['board_id' => $board->id, 'board_view_id' => $group->board_view_id]);
    $second_parent = $board->items()->create(['group_id' => $second_group->id, 'name' => 'Second', 'position' => 0]);
    $sub = $board->items()->create(['group_id' => $group->id, 'parent_id' => $first_parent->id, 'name' => 'Sub', 'position' => 0]);

    $response = $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/{$sub->id}/parent", ['parent_id' => $second_parent->id]);

    $response->assertOk()
        ->assertJsonPath('item.parent_id', $second_parent->id)
        ->assertJsonPath('item.group_id', $second_group->id);
});

test('an item cannot be converted into a subitem of a deleted item', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $deleted_parent = $board->items()->create(['group_id' => $group->id, 'name' => 'Gone', 'position' => 0]);
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Task', 'position' => 1]);
    $deleted_parent->delete();

    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/{$item->id}/parent", ['parent_id' => $deleted_parent->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('parent_id');
});

test('an item created below another one takes the next position and shifts later siblings', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $first = $board->items()->create(['group_id' => $group->id, 'name' => 'First', 'position' => 0]);
    $second = $board->items()->create(['group_id' => $group->id, 'name' => 'Second', 'position' => 1]);

    $response = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items", ['name' => 'Between', 'after_item_id' => $first->id]);

    $response->assertCreated()
        ->assertJsonPath('item.position', 1)
        ->assertJsonPath('item.group_id', $group->id)
        ->assertJsonPath('item.parent_id', null);
    expect($second->fresh()->position)->toBe(2);
    expect($first->fresh()->position)->toBe(0);
});

test('a subitem created below another subitem stays under the same parent', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $parent = $board->items()->create(['group_id' => $group->id, 'name' => 'Parent', 'position' => 0]);
    $sub = $board->items()->create(['group_id' => $group->id, 'parent_id' => $parent->id, 'name' => 'Sub', 'position' => 0]);
    $other_root = $board->items()->create(['group_id' => $group->id, 'name' => 'Other root', 'position' => 1]);

    $response = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items", ['name' => 'Below sub', 'after_item_id' => $sub->id]);

    $response->assertCreated()->assertJsonPath('item.parent_id', $parent->id)->assertJsonPath('item.position', 1);
    expect($other_root->fresh()->position)->toBe(1);
});

test('creating an item below an item from another board is rejected', function () {
    [$board, $group] = createItemTestBoard();
    [$other_board, $other_group] = createItemTestBoard();
    $user = User::factory()->create();
    $foreign = $other_board->items()->create(['group_id' => $other_group->id, 'name' => 'Foreign', 'position' => 0]);

    $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items", ['name' => 'Nope', 'after_item_id' => $foreign->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('after_item_id');
});

test('an archived subitem is left out of the index and the subitem count', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $parent = $board->items()->create(['group_id' => $group->id, 'name' => 'Parent', 'position' => 0]);
    $board->items()->create(['group_id' => $group->id, 'parent_id' => $parent->id, 'name' => 'Visible', 'position' => 0]);
    $archived = $board->items()->create(['group_id' => $group->id, 'parent_id' => $parent->id, 'name' => 'Archived', 'position' => 1]);

    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/archive", ['item_ids' => [$archived->id]])->assertOk();

    $response = $this->actingAs($user, 'api')->getJson("/api/boards/{$board->id}/items");

    $response->assertOk()
        ->assertJsonPath('data.0.subitem_count', 1)
        ->assertJsonCount(1, 'data.0.children')
        ->assertJsonPath('data.0.children.0.name', 'Visible');
});

test('duplicating an item keeps its priority flag and skips archived subitems', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $parent = $board->items()->create(['group_id' => $group->id, 'name' => 'Parent', 'position' => 0, 'is_priority' => true]);
    $board->items()->create(['group_id' => $group->id, 'parent_id' => $parent->id, 'name' => 'Live', 'position' => 0]);
    $board->items()->create(['group_id' => $group->id, 'parent_id' => $parent->id, 'name' => 'Archived', 'position' => 1, 'is_archived' => true]);

    $response = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items/duplicate", ['item_ids' => [$parent->id]]);

    $response->assertCreated()
        ->assertJsonPath('items.0.is_priority', true)
        ->assertJsonCount(1, 'items.0.children');
});

test('the items index serves a table in pages when a limit is given', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    // Two rows share a position, the id tie break keeps them on separate pages without overlap.
    $positions = [0, 1, 1, 2, 3];
    $ids = collect($positions)->map(fn ($position, $index) => $board->items()
        ->create(['group_id' => $group->id, 'name' => "Row {$index}", 'position' => $position])->id);

    $first = $this->actingAs($user, 'api')
        ->getJson("/api/boards/{$board->id}/items?group_ids[]={$group->id}&limit=2");
    $first->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.has_more', true)
        ->assertJsonPath('meta.next_offset', 2);

    $second = $this->actingAs($user, 'api')
        ->getJson("/api/boards/{$board->id}/items?group_ids[]={$group->id}&limit=2&offset=2");
    $last = $this->actingAs($user, 'api')
        ->getJson("/api/boards/{$board->id}/items?group_ids[]={$group->id}&limit=2&offset=4");
    $last->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.has_more', false)
        ->assertJsonPath('meta.next_offset', 5);

    $paged_ids = collect([$first, $second, $last])->flatMap(fn ($response) => collect($response->json('data'))->pluck('id'));
    // Every row exactly once, in position order (item ids are random, so ties follow id order).
    expect($paged_ids->unique()->count())->toBe(5)
        ->and($paged_ids->sort()->values()->all())->toBe($ids->sort()->values()->all())
        ->and($paged_ids->first())->toBe($ids->first())
        ->and($paged_ids->last())->toBe($ids->last());
});

test('the items index only_counts answers the matches per table without rows', function () {
    [$board, $group] = createItemTestBoard();
    $other_group = BoardGroup::factory()->create(['board_id' => $board->id]);
    $user = User::factory()->create();
    $board->items()->create(['group_id' => $group->id, 'name' => 'Launch plan', 'position' => 0]);
    $parent = $board->items()->create(['group_id' => $group->id, 'name' => 'Launch review', 'position' => 1]);
    $board->items()->create(['group_id' => $group->id, 'name' => 'Budget', 'position' => 2]);
    $board->items()->create(['group_id' => $other_group->id, 'name' => 'Launch party', 'position' => 0]);
    // Archived rows and subitems never count, the same as the rows the index serves.
    $board->items()->create(['group_id' => $other_group->id, 'name' => 'Launch old', 'position' => 1, 'is_archived' => true]);
    $board->items()->create(['group_id' => $group->id, 'parent_id' => $parent->id, 'name' => 'Launch subitem', 'position' => 0]);

    $this->actingAs($user, 'api')
        ->getJson("/api/boards/{$board->id}/items?search=launch&only_counts=1")
        ->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath("meta.group_counts.{$group->id}", 2)
        ->assertJsonPath("meta.group_counts.{$other_group->id}", 1);
});

test('the items index only_counts matches what the paged search serves', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    foreach (range(0, 4) as $position) {
        $board->items()->create(['group_id' => $group->id, 'name' => $position % 2 === 0 ? "Match {$position}" : "Other {$position}", 'position' => $position]);
    }

    $counts = $this->actingAs($user, 'api')
        ->getJson("/api/boards/{$board->id}/items?search=match&only_counts=1")
        ->json('meta.group_counts');
    $first = $this->actingAs($user, 'api')
        ->getJson("/api/boards/{$board->id}/items?search=match&group_ids[]={$group->id}&limit=2");
    $rest = $this->actingAs($user, 'api')
        ->getJson("/api/boards/{$board->id}/items?search=match&group_ids[]={$group->id}&limit=2&offset=2");

    $first->assertJsonPath('meta.has_more', true);
    $rest->assertJsonPath('meta.has_more', false);
    expect($counts[(string) $group->id])->toBe(3)
        ->and(count($first->json('data')) + count($rest->json('data')))->toBe(3);
});

test('the items index only_counts answers an empty object when nothing matches', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    $board->items()->create(['group_id' => $group->id, 'name' => 'Budget', 'position' => 0]);

    $response = $this->actingAs($user, 'api')
        ->getJson("/api/boards/{$board->id}/items?search=nothing-here&only_counts=1")
        ->assertOk()
        ->assertJsonPath('meta.total', 0);

    expect($response->getContent())->toContain('"group_counts":{}');
});

test('the items index without a limit keeps returning every row and no meta', function () {
    [$board, $group] = createItemTestBoard();
    $user = User::factory()->create();
    foreach (range(0, 2) as $position) {
        $board->items()->create(['group_id' => $group->id, 'name' => "Row {$position}", 'position' => $position]);
    }

    $this->actingAs($user, 'api')
        ->getJson("/api/boards/{$board->id}/items?group_ids[]={$group->id}")
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonMissingPath('meta');
});

test('the items index rejects a page larger than the maximum', function () {
    [$board] = createItemTestBoard();
    $user = User::factory()->create();

    $this->actingAs($user, 'api')
        ->getJson("/api/boards/{$board->id}/items?limit=501")
        ->assertUnprocessable();
});
