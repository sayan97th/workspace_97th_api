<?php

use App\Models\BoardActivityLog;
use App\Models\BoardGroup;
use App\Models\BoardItem;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use Illuminate\Support\Facades\DB;

/**
 * Covers "Always show subitems table": the item's expand arrow opens an empty
 * subitems table, and its "Add subitem" row creates the first subitem through
 * POST /api/boards/{board}/items with only `parent_id` and `name`. The API
 * must attach it to that item, never create a board level row, and report the
 * item with an empty `children` array before the first subitem exists.
 */
function createFirstSubitemBoard(string $edit_permission = 'everything'): array
{
    $owner = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $board = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
        'created_by_id' => $owner->id,
        'edit_permission' => $edit_permission,
    ]);
    $group = BoardGroup::factory()->create(['board_id' => $board->id, 'position' => 0]);
    $other_group = BoardGroup::factory()->create([
        'board_id' => $board->id,
        'board_view_id' => $group->board_view_id,
        'position' => 1,
    ]);
    $empty_item = $board->items()->create(['group_id' => $group->id, 'name' => 'No subitems yet', 'position' => 0]);

    return [$owner, $workspace, $board, $group, $other_group, $empty_item];
}

function addFirstSubitemMember(Workspace $workspace): User
{
    $user = User::factory()->create();
    DB::table('workspace_user')->insert([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'role' => 'member',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $user;
}

function addSubitemTo(WorkspaceNavigationItem $board, BoardItem $parent, User $user, string $name = 'New subitem', array $extra = [])
{
    return test()->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items", [
        'parent_id' => $parent->id,
        'name' => $name,
        ...$extra,
    ]);
}

// ── Empty table ───────────────────────────────────────────────────────────

test('an item without subitems is listed with an empty children array', function () {
    [$owner, , $board, , , $empty_item] = createFirstSubitemBoard();

    $this->actingAs($owner, 'api')
        ->getJson("/api/boards/{$board->id}/items")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $empty_item->id)
        ->assertJsonPath('data.0.subitem_count', 0)
        ->assertJsonPath('data.0.children', []);
});

// ── Creating the first subitem ────────────────────────────────────────────

test('the first subitem is created under its parent item', function () {
    [$owner, , $board, $group, , $empty_item] = createFirstSubitemBoard();

    addSubitemTo($board, $empty_item, $owner, 'First step')
        ->assertCreated()
        ->assertJsonPath('item.parent_id', $empty_item->id)
        ->assertJsonPath('item.group_id', $group->id)
        ->assertJsonPath('item.name', 'First step')
        ->assertJsonPath('item.children', []);

    expect($empty_item->children()->count())->toBe(1)
        ->and(BoardItem::where('board_id', $board->id)->whereNull('parent_id')->count())->toBe(1);
});

test('the first subitem shows under its parent when the board reloads', function () {
    [$owner, , $board, , , $empty_item] = createFirstSubitemBoard();
    $sub_id = addSubitemTo($board, $empty_item, $owner, 'First step')->json('item.id');

    $this->actingAs($owner, 'api')
        ->getJson("/api/boards/{$board->id}/items")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.subitem_count', 1)
        ->assertJsonCount(1, 'data.0.children')
        ->assertJsonPath('data.0.children.0.id', $sub_id)
        ->assertJsonPath('data.0.children.0.parent_id', $empty_item->id);
});

test('a subitem always takes its parent group, whatever group the client sends', function () {
    [$owner, , $board, $group, $other_group, $empty_item] = createFirstSubitemBoard();

    addSubitemTo($board, $empty_item, $owner, 'First step', ['group_id' => $other_group->id])
        ->assertCreated()
        ->assertJsonPath('item.group_id', $group->id);
});

test('later subitems are added after the first one', function () {
    [$owner, , $board, , , $empty_item] = createFirstSubitemBoard();

    $first_position = addSubitemTo($board, $empty_item, $owner, 'First')->json('item.position');
    $second_position = addSubitemTo($board, $empty_item, $owner, 'Second')->json('item.position');

    expect($second_position)->toBeGreaterThan($first_position)
        ->and($empty_item->children()->orderBy('position')->pluck('name')->all())->toBe(['First', 'Second']);
});

test('adding a subitem leaves the other items and their subitems untouched', function () {
    [$owner, , $board, $group, , $empty_item] = createFirstSubitemBoard();
    $sibling = $board->items()->create(['group_id' => $group->id, 'name' => 'Sibling', 'position' => 1]);
    $sibling_sub = $board->items()->create(['group_id' => $group->id, 'parent_id' => $sibling->id, 'name' => 'Sibling sub', 'position' => 0]);

    addSubitemTo($board, $empty_item, $owner)->assertCreated();

    expect($sibling->fresh()->position)->toBe(1)
        ->and($sibling->children()->pluck('id')->all())->toBe([$sibling_sub->id])
        ->and($sibling_sub->fresh()->position)->toBe(0)
        ->and($empty_item->fresh()->parent_id)->toBeNull();
});

test('creating the first subitem is logged as a subitem in the activity log', function () {
    [$owner, , $board, , , $empty_item] = createFirstSubitemBoard();
    $sub_id = addSubitemTo($board, $empty_item, $owner, 'First step')->json('item.id');

    $log = BoardActivityLog::where('board_id', $board->id)
        ->where('action', BoardActivityLog::ACTION_ITEM_CREATED)
        ->latest('id')
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->description)->toBe('Created subitem "First step"')
        ->and($log->meta['item_id'])->toBe($sub_id)
        ->and($log->meta['parent_id'])->toBe($empty_item->id);
});

// ── Validation ────────────────────────────────────────────────────────────

test('a subitem cannot be the parent of another subitem', function () {
    [$owner, , $board, , , $empty_item] = createFirstSubitemBoard();
    $sub = BoardItem::find(addSubitemTo($board, $empty_item, $owner)->json('item.id'));

    addSubitemTo($board, $sub, $owner, 'Too deep')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('parent_id');
});

test('a parent from another board is rejected', function () {
    [$owner, , $board] = createFirstSubitemBoard();
    [, , , , , $foreign_item] = createFirstSubitemBoard();

    addSubitemTo($board, $foreign_item, $owner)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('parent_id');

    expect($foreign_item->children()->count())->toBe(0);
});

test('a subitem needs a name', function () {
    [$owner, , $board, , , $empty_item] = createFirstSubitemBoard();

    addSubitemTo($board, $empty_item, $owner, '')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');

    expect($empty_item->children()->count())->toBe(0);
});

// ── Permissions ───────────────────────────────────────────────────────────

test('a view only board blocks members from adding the first subitem but not the owner', function () {
    [$owner, $workspace, $board, , , $empty_item] = createFirstSubitemBoard('view_only');
    $member = addFirstSubitemMember($workspace);

    addSubitemTo($board, $empty_item, $member)->assertForbidden();
    expect($empty_item->children()->count())->toBe(0);

    addSubitemTo($board, $empty_item, $owner)->assertCreated();
});

test('an edit content board lets members add the first subitem', function () {
    [, $workspace, $board, , , $empty_item] = createFirstSubitemBoard('content');
    $member = addFirstSubitemMember($workspace);

    addSubitemTo($board, $empty_item, $member)
        ->assertCreated()
        ->assertJsonPath('item.parent_id', $empty_item->id);
});
