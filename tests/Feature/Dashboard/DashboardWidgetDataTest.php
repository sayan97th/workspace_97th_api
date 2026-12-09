<?php

use App\Models\BoardColumn;
use App\Models\BoardGroup;
use App\Models\BoardItem;
use App\Models\BoardItemValue;
use App\Models\BoardView;
use App\Models\DashboardBoard;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use App\Services\Dashboard\DashboardDataService;
use Illuminate\Support\Facades\DB;

/**
 * `GET /api/dashboards/{item}/widget-data`: the one payload every widget reads. Only what a
 * viewer may see, only the Main table, only the values widgets use, and never more than
 * {@see DashboardDataService::maxItems()} items. The payload streams out and carries a
 * `version`, a client sending it back gets `{not_modified: true}` while nothing changed.
 */
function widgetDataLeaf(Workspace $workspace, string $label, array $attributes = []): WorkspaceNavigationItem
{
    return WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
        'label' => $label,
        ...$attributes,
    ]);
}

/**
 * A board with its Main table, one group and the dashboard connection.
 *
 * @return array{board: WorkspaceNavigationItem, view: BoardView, group: BoardGroup}
 */
function widgetDataBoard(WorkspaceNavigationItem $dashboard, string $label, int $position = 0, array $attributes = []): array
{
    $board = widgetDataLeaf($dashboard->workspace, $label, $attributes);
    $view = BoardView::factory()->create(['board_id' => $board->id]);
    $group = BoardGroup::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'name' => 'This week', 'position' => 0]);
    DashboardBoard::create(['dashboard_id' => $dashboard->id, 'board_id' => $board->id, 'position' => $position]);

    return ['board' => $board, 'view' => $view, 'group' => $group];
}

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->member = User::factory()->create();
    $this->workspace = Workspace::factory()->create(['name' => 'Fulfillment']);
    $this->workspace->users()->attach([
        $this->owner->id => ['role' => 'member'],
        $this->member->id => ['role' => 'member'],
    ]);
    $this->dashboard = widgetDataLeaf($this->workspace, 'Deliveries Dashboard', [
        'view_key' => WorkspaceNavigationItem::VIEW_KEY_DASHBOARD,
        'created_by_id' => $this->owner->id,
    ]);
    $this->url = "/api/dashboards/{$this->dashboard->id}/widget-data";
});

test('a dashboard without boards answers an empty payload', function () {
    $this->actingAs($this->owner, 'api')
        ->getJson($this->url)
        ->assertOk()
        ->assertJson([
            'boards' => [],
            'people' => [],
            'is_truncated' => false,
            'max_items' => DashboardDataService::maxItems(),
        ])
        ->assertJsonStructure(['version']);
});

test('boards follow the dashboard order and archived or deleted boards are left out', function () {
    $second = widgetDataBoard($this->dashboard, 'Second', 1);
    $first = widgetDataBoard($this->dashboard, 'First', 0);
    $archived = widgetDataBoard($this->dashboard, 'Archived', 2, ['is_archived' => true]);
    $deleted = widgetDataBoard($this->dashboard, 'Deleted', 3);
    $deleted['board']->delete();

    $labels = collect($this->actingAs($this->owner, 'api')->getJson($this->url)->assertOk()->json('boards'))->pluck('label')->all();

    expect($labels)->toBe(['First', 'Second']);
});

test('a column restricted to other people is left out for the viewer, but not for the board owner', function () {
    ['board' => $board, 'view' => $view, 'group' => $group] = widgetDataBoard($this->dashboard, 'Budgets', 0, ['created_by_id' => $this->owner->id]);
    $budget = BoardColumn::factory()->create([
        'board_id' => $board->id,
        'board_view_id' => $view->id,
        'label' => 'Budget',
        'type' => BoardColumn::TYPE_NUMBER,
        'view_restriction' => ['user_ids' => [$this->owner->id]],
    ]);
    BoardColumn::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'label' => 'Status', 'type' => BoardColumn::TYPE_STATUS]);
    $item = BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id, 'name' => 'Q1 launch']);
    BoardItemValue::create(['item_id' => $item->id, 'column_id' => $budget->id, 'value' => 5000]);

    $member_payload = $this->actingAs($this->member, 'api')->getJson($this->url)->assertOk();
    expect(collect($member_payload->json('boards.0.columns'))->pluck('label')->all())->toBe(['Status'])
        ->and($member_payload->json('boards.0.items.0.values'))->toBe([]);

    $owner_payload = $this->actingAs($this->owner, 'api')->getJson($this->url)->assertOk();
    expect(collect($owner_payload->json('boards.0.columns'))->pluck('label')->all())->toContain('Budget', 'Status')
        ->and($owner_payload->json("boards.0.items.0.values.{$budget->id}"))->toBe(5000);
});

test('only the Main table is read: archived groups, subitems and other tabs stay out', function () {
    ['board' => $board, 'view' => $view, 'group' => $group] = widgetDataBoard($this->dashboard, 'Orders');
    $archived_group = BoardGroup::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'name' => 'Old', 'is_archived' => true]);
    $other_tab = BoardView::factory()->kanban()->create(['board_id' => $board->id, 'position' => 1]);
    $other_tab_group = BoardGroup::factory()->create(['board_id' => $board->id, 'board_view_id' => $other_tab->id, 'name' => 'Kanban lane']);

    $parent = BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id, 'name' => 'Order 1']);
    BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id, 'parent_id' => $parent->id, 'name' => 'Subitem']);
    BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $archived_group->id, 'name' => 'In an archived group']);
    BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $other_tab_group->id, 'name' => 'On another tab']);

    $response = $this->actingAs($this->owner, 'api')->getJson($this->url)->assertOk();

    expect(collect($response->json('boards.0.groups'))->pluck('name')->all())->toBe(['This week'])
        ->and(collect($response->json('boards.0.items'))->pluck('name')->all())->toBe(['Order 1']);
});

test('items are listed by group position, then by their own position', function () {
    ['board' => $board, 'view' => $view, 'group' => $first_group] = widgetDataBoard($this->dashboard, 'Orders');
    $second_group = BoardGroup::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'name' => 'Next week', 'position' => 1]);

    BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $second_group->id, 'name' => 'C', 'position' => 0]);
    BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $first_group->id, 'name' => 'B', 'position' => 1]);
    BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $first_group->id, 'name' => 'A', 'position' => 0]);

    $names = collect($this->actingAs($this->owner, 'api')->getJson($this->url)->json('boards.0.items'))->pluck('name')->all();

    expect($names)->toBe(['A', 'B', 'C']);
});

test('only the column types widgets read are sent, and empty values are left out', function () {
    ['board' => $board, 'view' => $view, 'group' => $group] = widgetDataBoard($this->dashboard, 'Orders');
    $date = BoardColumn::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'label' => 'Due', 'type' => BoardColumn::TYPE_DATE]);
    $text = BoardColumn::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'label' => 'Client', 'type' => BoardColumn::TYPE_TEXT]);
    BoardColumn::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'label' => 'Notes', 'type' => BoardColumn::TYPE_BUTTON]);
    $item = BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id, 'name' => 'Order 1']);
    BoardItemValue::create(['item_id' => $item->id, 'column_id' => $date->id, 'value' => '2026-12-24']);
    BoardItemValue::create(['item_id' => $item->id, 'column_id' => $text->id, 'value' => '']);

    $response = $this->actingAs($this->owner, 'api')->getJson($this->url)->assertOk();

    expect(collect($response->json('boards.0.columns'))->pluck('label')->all())->toEqualCanonicalizing(['Due', 'Client'])
        ->and($response->json('boards.0.items.0.values'))->toBe([(string) $date->id => '2026-12-24']);
});

test('an item without values is sent with an empty object, not an empty list', function () {
    ['board' => $board, 'group' => $group] = widgetDataBoard($this->dashboard, 'Orders');
    BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id, 'name' => 'Blank']);

    $content = $this->actingAs($this->owner, 'api')->getJson($this->url)->assertOk()->streamedContent();

    expect($content)->toContain('"values":{}');
});

test('files keep only what a gallery shows, never their storage path', function () {
    ['board' => $board, 'view' => $view, 'group' => $group] = widgetDataBoard($this->dashboard, 'Assets');
    $files = BoardColumn::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'label' => 'Files', 'type' => BoardColumn::TYPE_FILES]);
    $item = BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id, 'name' => 'Cover']);
    BoardItemValue::create(['item_id' => $item->id, 'column_id' => $files->id, 'value' => [
        ['id' => 'f1', 'file_name' => 'cover.png', 'url' => 'https://cdn.test/cover.png', 'path' => 'private/boards/cover.png', 'disk' => 's3'],
        ['id' => 'f2', 'file_name' => 'broken.png'],
    ]]);

    $response = $this->actingAs($this->owner, 'api')->getJson($this->url)->assertOk();

    expect($response->json("boards.0.items.0.values.{$files->id}"))->toBe([
        ['id' => 'f1', 'file_name' => 'cover.png', 'url' => 'https://cdn.test/cover.png'],
    ]);
});

test('people are listed once each, with their name, across every board', function () {
    $first = widgetDataBoard($this->dashboard, 'First', 0);
    $second = widgetDataBoard($this->dashboard, 'Second', 1);

    foreach ([$first, $second] as $entry) {
        $people = BoardColumn::factory()->create(['board_id' => $entry['board']->id, 'board_view_id' => $entry['view']->id, 'label' => 'Owner', 'type' => BoardColumn::TYPE_PEOPLE]);
        $item = BoardItem::factory()->create(['board_id' => $entry['board']->id, 'group_id' => $entry['group']->id, 'name' => 'Task']);
        BoardItemValue::create(['item_id' => $item->id, 'column_id' => $people->id, 'value' => [$this->member->id, $this->owner->id]]);
    }

    $people = collect($this->actingAs($this->owner, 'api')->getJson($this->url)->assertOk()->json('people'));

    expect($people->pluck('id')->sort()->values()->all())->toBe(collect([(string) $this->owner->id, (string) $this->member->id])->sort()->values()->all())
        ->and($people->firstWhere('id', (string) $this->member->id)['full_name'])->toBe($this->member->full_name);
});

test('a dashboard stops reading items at the limit and says it was truncated', function () {
    config(['dashboard.widget_data.max_items' => 250, 'dashboard.widget_data.chunk_size' => 100]);
    $first = widgetDataBoard($this->dashboard, 'Big board', 0);
    $second = widgetDataBoard($this->dashboard, 'Second board', 1);

    // Inserted in bulk, and read back in several chunks.
    $now = now();
    $rows = [];
    for ($index = 0; $index < DashboardDataService::maxItems() - 1; $index++) {
        $rows[] = [
            'id' => 1000000000 + $index,
            'board_id' => $first['board']->id,
            'group_id' => $first['group']->id,
            'name' => "Item {$index}",
            'position' => $index,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('board_items')->insert($chunk);
    }
    BoardItem::factory()->count(2)->create(['board_id' => $second['board']->id, 'group_id' => $second['group']->id]);

    $response = $this->actingAs($this->owner, 'api')->getJson($this->url)->assertOk();

    expect($response->json('is_truncated'))->toBeTrue()
        ->and($response->json('max_items'))->toBe(250)
        ->and(count($response->json('boards.0.items')))->toBe(DashboardDataService::maxItems() - 1)
        ->and(collect($response->json('boards.0.items'))->pluck('position')->filter()->all())->toBe([])
        ->and(collect($response->json('boards.0.items'))->pluck('name')->take(3)->all())->toBe(['Item 0', 'Item 1', 'Item 2'])
        ->and(count($response->json('boards.1.items')))->toBe(1);
});

test('items follow the board order, table by table, across chunks', function () {
    config(['dashboard.widget_data.chunk_size' => 50]);
    ['board' => $board, 'view' => $view, 'group' => $first_group] = widgetDataBoard($this->dashboard, 'Orders');
    $top_group = BoardGroup::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'name' => 'Top', 'position' => -1]);
    $status = BoardColumn::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'label' => 'Status', 'type' => BoardColumn::TYPE_STATUS]);

    BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $first_group->id, 'name' => 'Later', 'position' => 0]);
    $second = BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $top_group->id, 'name' => 'Second', 'position' => 2]);
    BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $top_group->id, 'name' => 'First', 'position' => 1]);
    BoardItemValue::create(['item_id' => $second->id, 'column_id' => $status->id, 'value' => 'done']);

    $response = $this->actingAs($this->owner, 'api')->getJson($this->url)->assertOk();

    expect(collect($response->json('boards.0.items'))->pluck('name')->all())->toBe(['First', 'Second', 'Later'])
        ->and(collect($response->json('boards.0.groups'))->pluck('name')->all())->toBe(['Top', 'This week'])
        ->and($response->json('boards.0.items.1.values'))->toBe([(string) $status->id => 'done'])
        ->and($response->json('boards.0.items.0.group_id'))->toBe($top_group->id);
});

test('a client holding the current version gets not modified, until the board changes', function () {
    ['board' => $board, 'view' => $view, 'group' => $group] = widgetDataBoard($this->dashboard, 'Orders');
    $status = BoardColumn::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'label' => 'Status', 'type' => BoardColumn::TYPE_STATUS]);
    $item = BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id, 'name' => 'Launch']);

    $version = $this->actingAs($this->owner, 'api')->getJson($this->url)->assertOk()->json('version');
    expect($version)->toBeString()->not->toBeEmpty();

    $this->actingAs($this->owner, 'api')
        ->getJson("{$this->url}?version={$version}")
        ->assertOk()
        ->assertExactJson(['not_modified' => true, 'version' => $version]);

    // A value written, an item added or one deleted: each one is a new version.
    $this->travel(2)->seconds();
    $value = BoardItemValue::create(['item_id' => $item->id, 'column_id' => $status->id, 'value' => 'done']);
    $after_value = $this->actingAs($this->owner, 'api')->getJson("{$this->url}?version={$version}")->assertOk();
    expect($after_value->json('not_modified'))->toBeNull()
        ->and($after_value->json('boards.0.items.0.values'))->toBe([(string) $status->id => 'done'])
        ->and($after_value->json('version'))->not->toBe($version);

    $value->delete();
    $after_delete = $this->actingAs($this->owner, 'api')->getJson("{$this->url}?version={$after_value->json('version')}")->assertOk();
    expect($after_delete->json('not_modified'))->toBeNull()
        ->and($after_delete->json('boards.0.items.0.values'))->toBe([]);

    BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id, 'name' => 'Follow up']);
    $after_item = $this->actingAs($this->owner, 'api')->getJson("{$this->url}?version={$after_delete->json('version')}")->assertOk();
    expect(count($after_item->json('boards.0.items')))->toBe(2);
});

test('deleted items and subitems are never sent, and a delete is a new version', function () {
    ['board' => $board, 'view' => $view, 'group' => $group] = widgetDataBoard($this->dashboard, 'Orders');
    BoardColumn::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'label' => 'Hours', 'type' => BoardColumn::TYPE_NUMBER, 'scope' => BoardColumn::SCOPE_SUBITEM]);
    $kept = BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id, 'name' => 'Kept']);
    $deleted = BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id, 'name' => 'Deleted']);
    BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id, 'parent_id' => $kept->id, 'name' => 'Kept subitem']);
    $deleted_subitem = BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id, 'parent_id' => $kept->id, 'name' => 'Deleted subitem']);

    $version = $this->actingAs($this->owner, 'api')->getJson($this->url)->assertOk()->json('version');
    $deleted->delete();
    $deleted_subitem->delete();

    $response = $this->actingAs($this->owner, 'api')->getJson("{$this->url}?version={$version}")->assertOk();

    expect($response->json('not_modified'))->toBeNull()
        ->and(collect($response->json('boards.0.items'))->pluck('name')->all())->toBe(['Kept'])
        ->and(collect($response->json('boards.0.subitems'))->pluck('name')->all())->toBe(['Kept subitem']);
});

test('a version longer than any real one is rejected', function () {
    $this->actingAs($this->owner, 'api')
        ->getJson($this->url.'?version='.str_repeat('a', 65))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('version');
});

test('a viewer who cannot open a private connected board never receives its data', function () {
    widgetDataBoard($this->dashboard, 'Open board', 0);
    ['board' => $private] = widgetDataBoard($this->dashboard, 'Private board', 1, [
        'board_type' => WorkspaceNavigationItem::BOARD_TYPE_PRIVATE,
        'created_by_id' => $this->owner->id,
    ]);

    expect(collect($this->actingAs($this->member, 'api')->getJson($this->url)->json('boards'))->pluck('label')->all())
        ->toBe(['Open board']);

    $private->collaborators()->attach($this->member->id);

    expect(collect($this->actingAs($this->member, 'api')->getJson($this->url)->json('boards'))->pluck('label')->all())
        ->toBe(['Open board', 'Private board']);
});

test('subitems are sent with their own columns and their parent group, for a "Subitems of" X-axis', function () {
    ['board' => $board, 'view' => $view, 'group' => $group] = widgetDataBoard($this->dashboard, 'Orders');
    $status = BoardColumn::factory()->create([
        'board_id' => $board->id,
        'board_view_id' => $view->id,
        'label' => 'Stage',
        'type' => BoardColumn::TYPE_STATUS,
        'scope' => BoardColumn::SCOPE_SUBITEM,
        'config' => ['options' => [['id' => 'd', 'label' => 'Done', 'color' => '#00c875']]],
    ]);
    $owner = BoardColumn::factory()->create([
        'board_id' => $board->id,
        'board_view_id' => $view->id,
        'label' => 'Owner',
        'type' => BoardColumn::TYPE_PEOPLE,
        'scope' => BoardColumn::SCOPE_SUBITEM,
    ]);
    $parent = BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id, 'name' => 'Order 1']);
    $subitem = BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id, 'parent_id' => $parent->id, 'name' => 'Pack']);
    BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id, 'parent_id' => $parent->id, 'name' => 'Archived', 'is_archived' => true]);
    BoardItemValue::create(['item_id' => $subitem->id, 'column_id' => $status->id, 'value' => 'd']);
    BoardItemValue::create(['item_id' => $subitem->id, 'column_id' => $owner->id, 'value' => [$this->member->id]]);

    $response = $this->actingAs($this->owner, 'api')->getJson($this->url)->assertOk();

    expect(collect($response->json('boards.0.columns'))->pluck('label')->all())->toBe([])
        ->and(collect($response->json('boards.0.subitem_columns'))->pluck('label')->all())->toBe(['Stage', 'Owner'])
        ->and($response->json('boards.0.subitems'))->toHaveCount(1)
        ->and($response->json('boards.0.subitems.0'))->toMatchArray([
            'id' => $subitem->id,
            'name' => 'Pack',
            'parent_id' => $parent->id,
            'group_id' => $group->id,
        ])
        ->and($response->json("boards.0.subitems.0.values.{$status->id}"))->toBe('d')
        ->and(collect($response->json('people'))->pluck('id')->all())->toContain((string) $this->member->id);
});
