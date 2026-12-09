<?php

use App\Models\BoardColumn;
use App\Models\BoardGroup;
use App\Models\BoardItem;
use App\Models\BoardTag;
use App\Models\BoardView;
use App\Models\Notification;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use Illuminate\Support\Facades\Queue;

/*
 * New items on a filtered board (monday.com parity): the frontend sends the values the active filters ask for
 * (the Person filter's "me" assigns the creator, a single Status pick sets that label) with the create request,
 * so the item still matches the filters it was created under. These tests pin the API side of that contract.
 */

/**
 * @return array{0: WorkspaceNavigationItem, 1: BoardGroup, 2: BoardColumn, 3: BoardColumn, 4: BoardColumn, 5: User}
 */
function createFilterPrefillBoard(): array
{
    $workspace = Workspace::factory()->create();
    $board = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
    ]);
    $view = BoardView::factory()->create(['board_id' => $board->id, 'is_primary' => true, 'label' => 'Main table']);
    $group = BoardGroup::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id]);
    $column = fn (string $type, string $label, array $config = []) => BoardColumn::factory()->create([
        'board_id' => $board->id,
        'board_view_id' => $view->id,
        'type' => $type,
        'label' => $label,
        'config' => $config ?: null,
    ]);
    $owner = $column(BoardColumn::TYPE_PEOPLE, 'Owner');
    $status = $column(BoardColumn::TYPE_STATUS, 'Status', ['options' => [
        ['id' => 'working', 'label' => 'Working on it', 'color' => '#fdab3d'],
        ['id' => 'done', 'label' => 'Done', 'color' => '#00c875'],
    ]]);
    $dropdown = $column(BoardColumn::TYPE_DROPDOWN, 'Team', ['options' => [
        ['id' => 'design', 'label' => 'Design', 'color' => '#579bfc'],
        ['id' => 'web', 'label' => 'Web', 'color' => '#a25ddc'],
    ]]);
    $user = User::factory()->create();
    addBoardMembers($board, $user);

    return [$board, $group, $owner, $status, $dropdown, $user];
}

/**
 * The ids the server side filter keeps, the same query the board sends while a filter is active.
 *
 * @param  array<string, mixed>  $filter_state
 * @return array<int, int>
 */
function filterPrefillVisibleIds($test, WorkspaceNavigationItem $board, User $user, array $filter_state): array
{
    $query = http_build_query(['filter_state' => json_encode($filter_state), 'today' => '2026-12-07']);

    return collect($test->actingAs($user, 'api')->getJson("/api/boards/{$board->id}/items?{$query}")->assertOk()->json('data'))
        ->pluck('id')
        ->sort()
        ->values()
        ->all();
}

test('an item created under the Person filter "me" is assigned to its creator and stays in the filtered list', function () {
    [$board, $group, $owner, , , $user] = createFilterPrefillBoard();
    $other = User::factory()->create();
    addBoardMembers($board, $other);
    $theirs = $board->items()->create(['group_id' => $group->id, 'name' => 'Not mine', 'position' => 0]);
    $theirs->values()->create(['column_id' => $owner->id, 'value' => [(string) $other->id]]);

    $created_id = $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", [
            'name' => 'New item',
            'group_id' => $group->id,
            'values' => [(string) $owner->id => [(string) $user->id]],
        ])
        ->assertCreated()
        ->assertJsonPath("item.values.{$owner->id}", [(string) $user->id])
        ->json('item.id');

    expect(filterPrefillVisibleIds($this, $board, $user, ['selected_person_ids' => [(string) $user->id]]))->toBe([$created_id]);
});

test('an item created without any values is still assigned to its creator and stays in the "assigned to me" list', function () {
    [$board, $group, $owner, , , $user] = createFilterPrefillBoard();

    $created_id = $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", ['name' => 'New item', 'group_id' => $group->id])
        ->assertCreated()
        ->assertJsonPath("item.values.{$owner->id}", [(string) $user->id])
        ->json('item.id');

    expect(filterPrefillVisibleIds($this, $board, $user, ['selected_person_ids' => [(string) $user->id]]))->toBe([$created_id]);
});

test('an item the filters still hide is left out by the server filter', function () {
    [$board, $group, , $status, , $user] = createFilterPrefillBoard();

    $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", ['name' => 'New item', 'group_id' => $group->id])
        ->assertCreated();

    // Nothing sets a Status, so the row hold keeps it on screen for a moment, the server never returns it.
    expect(filterPrefillVisibleIds($this, $board, $user, ['quick_filter_selections' => [(string) $status->id => ['done']]]))->toBe([]);
});

test('a single Status quick pick and a Dropdown pick are stored with the new item and match the quick filter', function () {
    [$board, $group, , $status, $dropdown, $user] = createFilterPrefillBoard();

    $created_id = $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", [
            'name' => 'New item',
            'group_id' => $group->id,
            'values' => [(string) $status->id => 'done', (string) $dropdown->id => ['design']],
        ])
        ->assertCreated()
        ->assertJsonPath("item.values.{$status->id}", 'done')
        ->assertJsonPath("item.values.{$dropdown->id}", ['design'])
        ->json('item.id');

    expect(filterPrefillVisibleIds($this, $board, $user, ['quick_filter_selections' => [(string) $status->id => ['done']]]))->toBe([$created_id]);
    expect(filterPrefillVisibleIds($this, $board, $user, [
        'advanced_filter_rows' => [['column_id' => (string) $dropdown->id, 'condition' => 'is', 'value' => '', 'values' => ['design']]],
    ]))->toBe([$created_id]);
});

test('the toolbar New item keeps its top slot when it is created with filtered values', function () {
    [$board, $group, $owner, , , $user] = createFilterPrefillBoard();
    $first = $board->items()->create(['group_id' => $group->id, 'name' => 'First', 'position' => 0]);
    $second = $board->items()->create(['group_id' => $group->id, 'name' => 'Second', 'position' => 1]);

    $created_id = $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", [
            'name' => 'New item',
            'group_id' => $group->id,
            'position' => 0,
            'values' => [(string) $owner->id => [(string) $user->id]],
        ])
        ->assertCreated()
        ->assertJsonPath('item.position', 0)
        ->assertJsonPath("item.values.{$owner->id}", [(string) $user->id])
        ->json('item.id');

    expect(BoardItem::find($first->id)->position)->toBe(1)
        ->and(BoardItem::find($second->id)->position)->toBe(2)
        ->and(BoardItem::find($created_id)->position)->toBe(0);
});

test('Create below stores the filtered values on the new row right under the reference row', function () {
    [$board, $group, $owner, $status, , $user] = createFilterPrefillBoard();
    $reference = $board->items()->create(['group_id' => $group->id, 'name' => 'Reference', 'position' => 0]);
    $after = $board->items()->create(['group_id' => $group->id, 'name' => 'After', 'position' => 1]);

    $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", [
            'name' => 'New item',
            'after_item_id' => $reference->id,
            'values' => [(string) $owner->id => [(string) $user->id], (string) $status->id => 'working'],
        ])
        ->assertCreated()
        ->assertJsonPath('item.position', 1)
        ->assertJsonPath('item.group_id', $group->id)
        ->assertJsonPath("item.values.{$owner->id}", [(string) $user->id])
        ->assertJsonPath("item.values.{$status->id}", 'working');

    expect(BoardItem::find($after->id)->position)->toBe(2);
});

test('people from a filter who are not on the board are dropped from the new item', function () {
    [$board, $group, $owner, , , $user] = createFilterPrefillBoard();
    $outsider = User::factory()->create();

    $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", [
            'name' => 'New item',
            'group_id' => $group->id,
            'values' => [(string) $owner->id => [(string) $user->id, (string) $outsider->id]],
        ])
        ->assertCreated()
        ->assertJsonPath("item.values.{$owner->id}", [(string) $user->id]);
});

test('filtered values for a column the creator may not edit refuse the whole item', function () {
    [$board, $group, $owner, , , $user] = createFilterPrefillBoard();
    $allowed = User::factory()->create();
    addBoardMembers($board, $allowed);
    $owner->update(['edit_restriction' => ['user_ids' => [$allowed->id], 'team_ids' => []]]);

    // The frontend never prefills such a column (`can_edit_values` is false), the API refuses it anyway.
    $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", [
            'name' => 'New item',
            'group_id' => $group->id,
            'values' => [(string) $owner->id => [(string) $user->id]],
        ])
        ->assertForbidden();

    expect($board->items()->count())->toBe(0);

    $this->actingAs($user, 'api')->getJson("/api/boards/{$board->id}/columns")
        ->assertOk()
        ->assertJsonFragment(['id' => $owner->id, 'can_edit_values' => false]);
});

test('assigning yourself through the filter sends no notification, assigning the filtered teammate notifies them once', function () {
    Queue::fake();
    [$board, $group, $owner, , , $user] = createFilterPrefillBoard();
    $teammate = User::factory()->create();
    addBoardMembers($board, $teammate);

    $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items", [
        'name' => 'Mine',
        'group_id' => $group->id,
        'values' => [(string) $owner->id => [(string) $user->id]],
    ])->assertCreated();

    expect(Notification::where('type', Notification::TYPE_ASSIGNED)->count())->toBe(0);

    $item_id = $this->actingAs($user, 'api')->postJson("/api/boards/{$board->id}/items", [
        'name' => 'For my teammate',
        'group_id' => $group->id,
        'values' => [(string) $owner->id => [(string) $teammate->id]],
    ])->assertCreated()->json('item.id');

    expect(Notification::where('type', Notification::TYPE_ASSIGNED)->where('user_id', $teammate->id)->where('board_item_id', $item_id)->count())->toBe(1);
});

test('a Reporter column still gets the creator when the filter fills another People column', function () {
    [$board, $group, $owner, , , $user] = createFilterPrefillBoard();
    $teammate = User::factory()->create();
    addBoardMembers($board, $teammate);
    $reporter = BoardColumn::factory()->create([
        'board_id' => $board->id,
        'board_view_id' => $group->board_view_id,
        'type' => BoardColumn::TYPE_PEOPLE,
        'label' => 'Reporter',
        'config' => ['auto_assign_creator' => true],
    ]);

    $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", [
            'name' => 'New item',
            'group_id' => $group->id,
            'values' => [(string) $owner->id => [(string) $teammate->id]],
        ])
        ->assertCreated()
        ->assertJsonPath("item.values.{$owner->id}", [(string) $teammate->id])
        ->assertJsonPath("item.values.{$reporter->id}", [(string) $user->id]);
});

test('an item created in a "Client is Princess Cruises" filter view is tagged with that client and stays in the view', function () {
    [$board, $group, , , , $user] = createFilterPrefillBoard();
    $view = BoardView::where('board_id', $board->id)->firstOrFail();
    $client = BoardColumn::factory()->create([
        'board_id' => $board->id,
        'board_view_id' => $view->id,
        'type' => BoardColumn::TYPE_TAGS,
        'label' => 'Client',
    ]);
    $princess = $board->tags()->create(['label' => 'Princess Cruises', 'color' => '#c4c4c4', 'position' => 0]);
    $other = $board->tags()->create(['label' => 'Autumn', 'color' => '#579bfc', 'position' => 1]);
    $other_item = $board->items()->create(['group_id' => $group->id, 'name' => 'Other client', 'position' => 0]);
    $other_item->values()->create(['column_id' => $client->id, 'value' => [(string) $other->id]]);

    $created_id = $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", [
            'name' => 'PCL test',
            'group_id' => $group->id,
            'values' => [(string) $client->id => [(string) $princess->id]],
        ])
        ->assertCreated()
        ->assertJsonPath("item.values.{$client->id}", [(string) $princess->id])
        ->json('item.id');

    expect(filterPrefillVisibleIds($this, $board, $user, [
        'advanced_filter_rows' => [['column_id' => (string) $client->id, 'condition' => 'is', 'value' => '', 'values' => [(string) $princess->id]]],
    ]))->toBe([$created_id]);
});

test('text, number and checkbox values from "Is" filters are stored with the new item and match those filters', function () {
    [$board, $group, , , , $user] = createFilterPrefillBoard();
    $view = BoardView::where('board_id', $board->id)->firstOrFail();
    $column = fn (string $type, string $label) => BoardColumn::factory()->create([
        'board_id' => $board->id,
        'board_view_id' => $view->id,
        'type' => $type,
        'label' => $label,
    ]);
    $account = $column(BoardColumn::TYPE_TEXT, 'Account');
    $hours = $column(BoardColumn::TYPE_NUMBER, 'Hours');
    $billable = $column(BoardColumn::TYPE_CHECKBOX, 'Billable');
    $board->items()->create(['group_id' => $group->id, 'name' => 'Unrelated', 'position' => 0]);

    $created_id = $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", [
            'name' => 'New item',
            'group_id' => $group->id,
            'values' => [(string) $account->id => 'Princess Cruises', (string) $hours->id => 3, (string) $billable->id => true],
        ])
        ->assertCreated()
        ->json('item.id');

    expect(filterPrefillVisibleIds($this, $board, $user, [
        'advanced_filter_operator' => 'and',
        'advanced_filter_rows' => [
            ['column_id' => (string) $account->id, 'condition' => 'is', 'value' => 'princess cruises', 'values' => []],
            ['column_id' => (string) $hours->id, 'condition' => 'equals', 'value' => '3', 'values' => []],
            ['column_id' => (string) $billable->id, 'condition' => 'is_checked', 'value' => '', 'values' => []],
        ],
    ]))->toBe([$created_id]);
});

/**
 * A "Client" Tags column with two board tags, the shape of the client's filter views.
 *
 * @return array{0: BoardColumn, 1: BoardTag, 2: BoardTag}
 */
function addClientTagsColumn(WorkspaceNavigationItem $board): array
{
    $view = BoardView::where('board_id', $board->id)->firstOrFail();
    $client = BoardColumn::factory()->create([
        'board_id' => $board->id,
        'board_view_id' => $view->id,
        'type' => BoardColumn::TYPE_TAGS,
        'label' => 'Client',
    ]);
    $princess = $board->tags()->create(['label' => 'Princess Cruises', 'color' => '#c4c4c4', 'position' => 0]);
    $autumn = $board->tags()->create(['label' => 'Autumn', 'color' => '#579bfc', 'position' => 1]);

    return [$client, $princess, $autumn];
}

function addPrefillColumn(WorkspaceNavigationItem $board, string $type, string $label): BoardColumn
{
    $view = BoardView::where('board_id', $board->id)->firstOrFail();

    return BoardColumn::factory()->create([
        'board_id' => $board->id,
        'board_view_id' => $view->id,
        'type' => $type,
        'label' => $label,
    ]);
}

test('a client view item gets the client tag and is still assigned to its creator', function () {
    [$board, $group, $owner, , , $user] = createFilterPrefillBoard();
    [$client, $princess] = addClientTagsColumn($board);

    $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", [
            'name' => 'PCL test',
            'group_id' => $group->id,
            'values' => [(string) $client->id => [(string) $princess->id]],
        ])
        ->assertCreated()
        ->assertJsonPath("item.values.{$client->id}", [(string) $princess->id])
        ->assertJsonPath("item.values.{$owner->id}", [(string) $user->id]);
});

test('an item tagged with one client never shows in another client view', function () {
    [$board, $group, , , , $user] = createFilterPrefillBoard();
    [$client, $princess, $autumn] = addClientTagsColumn($board);

    $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", [
            'name' => 'PCL test',
            'group_id' => $group->id,
            'values' => [(string) $client->id => [(string) $princess->id]],
        ])
        ->assertCreated();

    expect(filterPrefillVisibleIds($this, $board, $user, [
        'advanced_filter_rows' => [['column_id' => (string) $client->id, 'condition' => 'is', 'value' => '', 'values' => [(string) $autumn->id]]],
    ]))->toBe([]);
});

test('a client view quick pick matches the tagged item', function () {
    [$board, $group, , , , $user] = createFilterPrefillBoard();
    [$client, $princess] = addClientTagsColumn($board);

    $created_id = $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", [
            'name' => 'PCL test',
            'group_id' => $group->id,
            'values' => [(string) $client->id => [(string) $princess->id]],
        ])
        ->assertCreated()
        ->json('item.id');

    expect(filterPrefillVisibleIds($this, $board, $user, [
        'quick_filter_selections' => [(string) $client->id => [(string) $princess->id]],
    ]))->toBe([$created_id]);
});

test('an item created without the client tag is left out of the client view', function () {
    [$board, $group, , , , $user] = createFilterPrefillBoard();
    [$client, $princess] = addClientTagsColumn($board);

    $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", ['name' => 'PCL test', 'group_id' => $group->id])
        ->assertCreated();

    // This is the case the row hold and its Keep pin cover on the frontend.
    expect(filterPrefillVisibleIds($this, $board, $user, [
        'advanced_filter_rows' => [['column_id' => (string) $client->id, 'condition' => 'is', 'value' => '', 'values' => [(string) $princess->id]]],
    ]))->toBe([]);
});

test('a client tag for a Client column the creator may not edit refuses the whole item', function () {
    [$board, $group, , , , $user] = createFilterPrefillBoard();
    [$client, $princess] = addClientTagsColumn($board);
    $allowed = User::factory()->create();
    addBoardMembers($board, $allowed);
    $client->update(['edit_restriction' => ['user_ids' => [$allowed->id], 'team_ids' => []]]);

    $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", [
            'name' => 'PCL test',
            'group_id' => $group->id,
            'values' => [(string) $client->id => [(string) $princess->id]],
        ])
        ->assertForbidden();

    expect(BoardItem::where('board_id', $board->id)->where('name', 'PCL test')->exists())->toBeFalse();
});

test('an exact date from a date filter is stored and matches that filter', function () {
    [$board, $group, , , , $user] = createFilterPrefillBoard();
    $due = addPrefillColumn($board, BoardColumn::TYPE_DATE, 'Due');
    $board->items()->create(['group_id' => $group->id, 'name' => 'No date', 'position' => 0]);

    $created_id = $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", [
            'name' => 'New item',
            'group_id' => $group->id,
            'values' => [(string) $due->id => '2026-12-07'],
        ])
        ->assertCreated()
        ->assertJsonPath("item.values.{$due->id}", '2026-12-07')
        ->json('item.id');

    expect(filterPrefillVisibleIds($this, $board, $user, [
        'advanced_filter_rows' => [['column_id' => (string) $due->id, 'condition' => 'is', 'value' => '2026-12-07', 'values' => []]],
    ]))->toBe([$created_id]);
    // The listing runs with today = 2026-12-07, so a "today" rule matches the same item.
    expect(filterPrefillVisibleIds($this, $board, $user, [
        'advanced_filter_rows' => [['column_id' => (string) $due->id, 'condition' => 'is', 'value' => 'today', 'values' => []]],
    ]))->toBe([$created_id]);
});

test('a rating from a rating filter is stored and matches that filter', function () {
    [$board, $group, , , , $user] = createFilterPrefillBoard();
    $rating = addPrefillColumn($board, BoardColumn::TYPE_RATING, 'Score');

    $created_id = $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", [
            'name' => 'New item',
            'group_id' => $group->id,
            'values' => [(string) $rating->id => 4],
        ])
        ->assertCreated()
        ->json('item.id');

    expect(filterPrefillVisibleIds($this, $board, $user, [
        'advanced_filter_rows' => [['column_id' => (string) $rating->id, 'condition' => 'equals', 'value' => '4', 'values' => []]],
    ]))->toBe([$created_id]);
});

test('long text and email values from "Is" filters are stored and match those filters', function () {
    [$board, $group, , , , $user] = createFilterPrefillBoard();
    $notes = addPrefillColumn($board, BoardColumn::TYPE_LONG_TEXT, 'Notes');
    $email = addPrefillColumn($board, BoardColumn::TYPE_EMAIL, 'Contact');

    $created_id = $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", [
            'name' => 'New item',
            'group_id' => $group->id,
            'values' => [(string) $notes->id => 'Weekly planning', (string) $email->id => 'client@example.com'],
        ])
        ->assertCreated()
        ->json('item.id');

    expect(filterPrefillVisibleIds($this, $board, $user, [
        'advanced_filter_operator' => 'and',
        'advanced_filter_rows' => [
            ['column_id' => (string) $notes->id, 'condition' => 'is', 'value' => 'Weekly planning', 'values' => []],
            ['column_id' => (string) $email->id, 'condition' => 'is', 'value' => 'client@example.com', 'values' => []],
        ],
    ]))->toBe([$created_id]);
});

test('a client tag prefilled under "Create below" lands right under the reference row', function () {
    [$board, $group, , , , $user] = createFilterPrefillBoard();
    [$client, $princess] = addClientTagsColumn($board);
    $reference = $board->items()->create(['group_id' => $group->id, 'name' => 'Reference', 'position' => 0]);
    $reference->values()->create(['column_id' => $client->id, 'value' => [(string) $princess->id]]);
    $after = $board->items()->create(['group_id' => $group->id, 'name' => 'After', 'position' => 1]);

    $this->actingAs($user, 'api')
        ->postJson("/api/boards/{$board->id}/items", [
            'name' => 'PCL test',
            'after_item_id' => $reference->id,
            'values' => [(string) $client->id => [(string) $princess->id]],
        ])
        ->assertCreated()
        ->assertJsonPath('item.position', 1)
        ->assertJsonPath("item.values.{$client->id}", [(string) $princess->id]);

    expect(BoardItem::find($after->id)->position)->toBe(2);
});
