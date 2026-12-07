<?php

use App\Models\BoardColumn;
use App\Models\BoardGroup;
use App\Models\BoardItem;
use App\Models\BoardView;
use App\Models\Notification;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use App\Services\Board\BoardPeopleAutoAssigner;
use Illuminate\Support\Facades\Queue;

/*
 * Every new item is assigned to the person who created it, in the first People column of its board (client
 * request, monday.com parity), whatever filters the board shows. A person already set on that column, by the
 * request, the board's filters or an "item created" automation, is never replaced.
 */

/**
 * @return array{0: WorkspaceNavigationItem, 1: BoardView, 2: BoardGroup, 3: User}
 */
function createCreatorAssignBoard(): array
{
    $workspace = Workspace::factory()->create();
    $board = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
    ]);
    $view = BoardView::factory()->create(['board_id' => $board->id, 'is_primary' => true, 'label' => 'Main table']);
    $group = BoardGroup::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id]);
    $user = User::factory()->create();
    addBoardMembers($board, $user);

    return [$board, $view, $group, $user];
}

function createCreatorAssignColumn(WorkspaceNavigationItem $board, BoardView $view, string $label, int $position, array $extra = []): BoardColumn
{
    return BoardColumn::factory()->create([
        'board_id' => $board->id,
        'board_view_id' => $view->id,
        'type' => BoardColumn::TYPE_PEOPLE,
        'label' => $label,
        'position' => $position,
        'config' => null,
        ...$extra,
    ]);
}

test('a new item is assigned to its creator in the board\'s People column, with no filter involved', function () {
    [$board, $view, $group, $user] = createCreatorAssignBoard();
    $owner = createCreatorAssignColumn($board, $view, 'Owner', 1);

    $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", ['name' => 'Update homepage', 'group_id' => $group->id])
        ->assertCreated()
        ->assertJsonPath("item.values.{$owner->id}", [(string) $user->id]);
});

test('each person who creates an item gets it', function () {
    [$board, $view, $group, $ernesto] = createCreatorAssignBoard();
    $jamie = User::factory()->create();
    addBoardMembers($board, $jamie);
    $owner = createCreatorAssignColumn($board, $view, 'Owner', 1);

    foreach ([$ernesto, $jamie] as $creator) {
        $this->actingAs($creator, 'api')
            ->postJson("/api/boards/{$board->id}/items", ['name' => "By {$creator->id}", 'group_id' => $group->id])
            ->assertCreated()
            ->assertJsonPath("item.values.{$owner->id}", [(string) $creator->id]);
    }
});

test('only the first People column by position gets the creator', function () {
    [$board, $view, $group, $user] = createCreatorAssignBoard();
    $second = createCreatorAssignColumn($board, $view, 'Reviewer', 5);
    $first = createCreatorAssignColumn($board, $view, 'Owner', 2);

    $item_id = $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", ['name' => 'Task', 'group_id' => $group->id])
        ->assertCreated()
        ->assertJsonPath("item.values.{$first->id}", [(string) $user->id])
        ->json('item.id');

    $this->assertDatabaseMissing('board_item_values', ['item_id' => $item_id, 'column_id' => $second->id]);
});

test('a Reporter column is skipped when picking the column, and still gets the creator itself', function () {
    [$board, $view, $group, $user] = createCreatorAssignBoard();
    $reporter = createCreatorAssignColumn($board, $view, 'Reporter', 0, ['config' => ['auto_assign_creator' => true]]);
    $owner = createCreatorAssignColumn($board, $view, 'Owner', 1);

    $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", ['name' => 'Task', 'group_id' => $group->id])
        ->assertCreated()
        ->assertJsonPath("item.values.{$reporter->id}", [(string) $user->id])
        ->assertJsonPath("item.values.{$owner->id}", [(string) $user->id]);
});

test('a person sent with the new item is never replaced or joined by the creator', function () {
    [$board, $view, $group, $user] = createCreatorAssignBoard();
    $teammate = User::factory()->create();
    addBoardMembers($board, $teammate);
    $owner = createCreatorAssignColumn($board, $view, 'Owner', 1);

    $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", [
            'name' => 'For my teammate',
            'group_id' => $group->id,
            'values' => [(string) $owner->id => [(string) $teammate->id]],
        ])
        ->assertCreated()
        ->assertJsonPath("item.values.{$owner->id}", [(string) $teammate->id]);
});

test('values for other columns sent with the item (a Kanban lane, a Calendar day) still get the creator', function () {
    [$board, $view, $group, $user] = createCreatorAssignBoard();
    $owner = createCreatorAssignColumn($board, $view, 'Owner', 1);
    $status = BoardColumn::factory()->create([
        'board_id' => $board->id,
        'board_view_id' => $view->id,
        'type' => BoardColumn::TYPE_STATUS,
        'position' => 2,
        'config' => ['options' => [['id' => 'working', 'label' => 'Working on it', 'color' => '#fdab3d']]],
    ]);

    $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", [
            'name' => 'Kanban card',
            'group_id' => $group->id,
            'values' => [(string) $status->id => 'working'],
        ])
        ->assertCreated()
        ->assertJsonPath("item.values.{$status->id}", 'working')
        ->assertJsonPath("item.values.{$owner->id}", [(string) $user->id]);
});

test('New item at the top and Create below assign the creator too', function () {
    [$board, $view, $group, $user] = createCreatorAssignBoard();
    $owner = createCreatorAssignColumn($board, $view, 'Owner', 1);
    $reference = $board->items()->create(['group_id' => $group->id, 'name' => 'Reference', 'position' => 0]);

    $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", ['name' => 'Top', 'group_id' => $group->id, 'position' => 0])
        ->assertCreated()
        ->assertJsonPath("item.values.{$owner->id}", [(string) $user->id]);

    $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", ['name' => 'Below', 'after_item_id' => $reference->id])
        ->assertCreated()
        ->assertJsonPath("item.values.{$owner->id}", [(string) $user->id]);
});

test('subitems are never auto assigned', function () {
    [$board, $view, $group, $user] = createCreatorAssignBoard();
    createCreatorAssignColumn($board, $view, 'Owner', 1);
    $sub_owner = createCreatorAssignColumn($board, $view, 'Sub owner', 2, ['scope' => BoardColumn::SCOPE_SUBITEM]);
    $parent = $board->items()->create(['group_id' => $group->id, 'name' => 'Parent', 'position' => 0]);

    $sub_id = $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", ['name' => 'Step', 'parent_id' => $parent->id])
        ->assertCreated()
        ->json('item.id');

    $this->assertDatabaseMissing('board_item_values', ['item_id' => $sub_id, 'column_id' => $sub_owner->id]);
});

test('a board without People columns creates items as before', function () {
    [$board, , $group, $user] = createCreatorAssignBoard();

    $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", ['name' => 'Task', 'group_id' => $group->id])
        ->assertCreated()
        ->assertJsonPath('item.values', []);
});

test('a People column on another tab is never used', function () {
    [$board, $view, $group, $user] = createCreatorAssignBoard();
    $other_view = BoardView::factory()->create(['board_id' => $board->id, 'is_primary' => false, 'label' => 'Other']);
    $elsewhere = createCreatorAssignColumn($board, $other_view, 'Owner elsewhere', 0);

    $item_id = $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", ['name' => 'Task', 'group_id' => $group->id])
        ->assertCreated()
        ->json('item.id');

    $this->assertDatabaseMissing('board_item_values', ['item_id' => $item_id, 'column_id' => $elsewhere->id]);
});

test('assigning the creator sends no notification, handing the item to someone else notifies them', function () {
    Queue::fake();
    [$board, $view, $group, $user] = createCreatorAssignBoard();
    $teammate = User::factory()->create();
    addBoardMembers($board, $teammate);
    $owner = createCreatorAssignColumn($board, $view, 'Owner', 1);

    $item_id = $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", ['name' => 'Task', 'group_id' => $group->id])
        ->assertCreated()
        ->json('item.id');

    expect(Notification::where('type', Notification::TYPE_ASSIGNED)->count())->toBe(0);

    $this->actingAs($user, 'api')
        ->patchJson("/api/boards/{$board->id}/items/{$item_id}/values", ['values' => [(string) $owner->id => [(string) $teammate->id]]])
        ->assertOk();

    expect(BoardItem::find($item_id)->values()->where('column_id', $owner->id)->value('value'))->toBe([(string) $teammate->id])
        ->and(Notification::where('type', Notification::TYPE_ASSIGNED)->where('user_id', $teammate->id)->count())->toBe(1);
});

test('items added without a creator (imports, seeds) are left alone', function () {
    [$board, $view, $group] = createCreatorAssignBoard();
    $owner = createCreatorAssignColumn($board, $view, 'Owner', 1);
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Imported', 'position' => 0]);

    expect(app(BoardPeopleAutoAssigner::class)->assignCreatorToFirstPeopleColumn($item))->toBeNull();
    $this->assertDatabaseMissing('board_item_values', ['item_id' => $item->id, 'column_id' => $owner->id]);
});

test('a creator who is no longer on the board is not assigned', function () {
    [$board, $view, $group] = createCreatorAssignBoard();
    $owner = createCreatorAssignColumn($board, $view, 'Owner', 1);
    $outsider = User::factory()->create();
    $item = $board->items()->create(['group_id' => $group->id, 'name' => 'Moved in', 'position' => 0, 'created_by_id' => $outsider->id]);

    expect(app(BoardPeopleAutoAssigner::class)->assignCreatorToFirstPeopleColumn($item))->toBeNull();
    $this->assertDatabaseMissing('board_item_values', ['item_id' => $item->id, 'column_id' => $owner->id]);
});
