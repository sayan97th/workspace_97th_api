<?php

use App\Models\DashboardBoard;
use App\Models\DashboardWidget;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use App\Services\Dashboard\DashboardBoardService;
use App\Services\Dashboard\DashboardWidgetService;

/**
 * The limits and the clean up a dashboard applies to what it is sent: connected boards,
 * the shared filter, the "Connect boards" picker and widgets.
 */
function dashboardValidationLeaf(Workspace $workspace, string $label, array $attributes = []): WorkspaceNavigationItem
{
    return WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
        'label' => $label,
        ...$attributes,
    ]);
}

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->workspace = Workspace::factory()->create(['name' => 'Fulfillment']);
    $this->dashboard = dashboardValidationLeaf($this->workspace, 'Weekly Dashboard', [
        'view_key' => WorkspaceNavigationItem::VIEW_KEY_DASHBOARD,
        'created_by_id' => $this->user->id,
    ]);
    $this->board = dashboardValidationLeaf($this->workspace, 'Sprint Board');
    $this->url = "/api/dashboards/{$this->dashboard->id}";
});

// Connected boards

test('connecting more than 50 boards is refused with a clear message', function () {
    $board_ids = range(1, DashboardBoardService::MAX_CONNECTED_BOARDS + 1);

    $this->actingAs($this->user, 'api')
        ->putJson("{$this->url}/boards", ['board_ids' => $board_ids])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['board_ids' => 'A dashboard can connect up to 50 boards.']);
});

test('board ids must be present, unique integers', function () {
    $this->actingAs($this->user, 'api')
        ->putJson("{$this->url}/boards", [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('board_ids');

    $this->actingAs($this->user, 'api')
        ->putJson("{$this->url}/boards", ['board_ids' => [$this->board->id, $this->board->id]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('board_ids.0');

    $this->actingAs($this->user, 'api')
        ->putJson("{$this->url}/boards", ['board_ids' => ['not a number']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('board_ids.0');
});

test('a board id that does not exist is refused', function () {
    $this->actingAs($this->user, 'api')
        ->putJson("{$this->url}/boards", ['board_ids' => [999999999]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['board_ids' => 'Some of these boards cannot be connected to this dashboard.']);
});

test('an empty list disconnects every board', function () {
    DashboardBoard::create(['dashboard_id' => $this->dashboard->id, 'board_id' => $this->board->id, 'position' => 0]);

    $this->actingAs($this->user, 'api')
        ->putJson("{$this->url}/boards", ['board_ids' => []])
        ->assertOk()
        ->assertJsonCount(0, 'data');

    expect(DashboardBoard::where('dashboard_id', $this->dashboard->id)->exists())->toBeFalse();
});

test('a new connection records who made it and an existing one keeps its author', function () {
    $other_user = User::factory()->create();
    $second = dashboardValidationLeaf($this->workspace, 'Backlog');
    DashboardBoard::create(['dashboard_id' => $this->dashboard->id, 'board_id' => $this->board->id, 'position' => 0, 'created_by_id' => $other_user->id]);

    $this->actingAs($this->user, 'api')
        ->putJson("{$this->url}/boards", ['board_ids' => [$second->id, $this->board->id]])
        ->assertOk()
        ->assertJsonPath('data.0.position', 0)
        ->assertJsonPath('data.1.position', 1);

    $links = DashboardBoard::where('dashboard_id', $this->dashboard->id)->get()->keyBy('board_id');
    expect($links[$second->id]->created_by_id)->toBe($this->user->id)
        ->and($links[$this->board->id]->created_by_id)->toBe($other_user->id)
        ->and($links[$this->board->id]->position)->toBe(1);
});

test('archived and deleted boards are left out of the connected boards', function () {
    $archived = dashboardValidationLeaf($this->workspace, 'Old Board', ['is_archived' => true]);
    $deleted = dashboardValidationLeaf($this->workspace, 'Deleted Board');
    foreach ([$this->board, $archived, $deleted] as $position => $board) {
        DashboardBoard::create(['dashboard_id' => $this->dashboard->id, 'board_id' => $board->id, 'position' => $position]);
    }
    $deleted->delete();

    $this->actingAs($this->user, 'api')
        ->getJson("{$this->url}/boards")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->board->id)
        ->assertJsonPath('max_boards', DashboardBoardService::MAX_CONNECTED_BOARDS);
});

// "Connect boards" picker

test('board options leave out private boards the viewer was not added to and show the folder path', function () {
    $owner = User::factory()->create();
    dashboardValidationLeaf($this->workspace, 'Secret Board', [
        'board_type' => WorkspaceNavigationItem::BOARD_TYPE_PRIVATE,
        'created_by_id' => $owner->id,
    ]);
    $folder = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $this->workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_GROUP,
        'parent_id' => null,
        'label' => 'Marketing',
    ]);
    dashboardValidationLeaf($this->workspace, 'Campaigns', ['parent_id' => $folder->id]);

    $options = collect(
        $this->actingAs($this->user, 'api')->getJson("{$this->url}/board-options")->assertOk()->json('data')
    )->keyBy('label');

    expect($options->keys()->all())->not->toContain('Secret Board', 'Marketing')
        ->and($options['Campaigns']['folder_path'])->toBe([['id' => $folder->id, 'label' => 'Marketing']])
        ->and($options['Sprint Board']['folder_path'])->toBe([]);
});

test('board options are sorted by name and a % search is not a wildcard', function () {
    dashboardValidationLeaf($this->workspace, 'Alpha');
    dashboardValidationLeaf($this->workspace, '100% Done');

    $labels = collect($this->actingAs($this->user, 'api')->getJson("{$this->url}/board-options")->json('data'))->pluck('label')->all();
    $sorted = $labels;
    sort($sorted);
    expect($labels)->toBe($sorted);

    // `%` is escaped, so it never works as a wildcard listing every board (MySQL then matches
    // "100% Done" only; SQLite, used by the tests, has no default LIKE escape and matches none).
    $wildcard_labels = collect(
        $this->actingAs($this->user, 'api')->getJson("{$this->url}/board-options?search=".urlencode('%'))->assertOk()->json('data')
    )->pluck('label')->all();
    expect($wildcard_labels)->not->toContain('Alpha', 'Sprint Board');

    $this->actingAs($this->user, 'api')
        ->getJson("{$this->url}/board-options?search=nothing-matches")
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

// Shared filter

test('a dashboard that never saved a filter answers the defaults, with board filters as an object', function () {
    $response = $this->actingAs($this->user, 'api')
        ->getJson("{$this->url}/boards")
        ->assertOk()
        ->assertJsonPath('settings.search_query', '')
        ->assertJsonPath('settings.person_ids', []);

    expect($response->getContent())->toContain('"board_filters":{}');
});

test('the filter keeps people once each, as strings, and drops empty board filters', function () {
    DashboardBoard::create(['dashboard_id' => $this->dashboard->id, 'board_id' => $this->board->id, 'position' => 0]);

    $this->actingAs($this->user, 'api')
        ->putJson("{$this->url}/settings", [
            'person_ids' => ['7', '7', '9'],
            'board_filters' => [
                (string) $this->board->id => ['quick_filter_selections' => ['12' => []], 'advanced_filter_rows' => []],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('settings.search_query', '')
        ->assertJsonPath('settings.person_ids', ['7', '9'])
        ->assertJsonMissingPath("settings.board_filters.{$this->board->id}");
});

test('the filter is validated before it is saved', function (array $payload, string $error_key) {
    $this->actingAs($this->user, 'api')
        ->putJson("{$this->url}/settings", $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($error_key);
})->with([
    'a search longer than 255 characters' => [['search_query' => str_repeat('a', 256)], 'search_query'],
    'more than 100 people' => [['person_ids' => array_map('strval', range(1, 101))], 'person_ids'],
    'people that are not a list' => [['person_ids' => 'everyone'], 'person_ids'],
    'an unknown rule operator' => [['board_filters' => ['1' => ['advanced_filter_operator' => 'xor']]], 'board_filters.1.advanced_filter_operator'],
    'more than 30 rules on a board' => [['board_filters' => ['1' => ['advanced_filter_rows' => array_fill(0, 31, ['column_id' => 'name', 'condition' => 'contains'])]]], 'board_filters.1.advanced_filter_rows'],
]);

test('saving the filter never touches the other dashboard settings', function () {
    $this->dashboard->update(['dashboard_settings' => ['widgets_seeded' => true, 'search_query' => 'old']]);

    $this->actingAs($this->user, 'api')
        ->putJson("{$this->url}/settings", ['search_query' => 'new'])
        ->assertOk();

    expect($this->dashboard->fresh()->dashboard_settings)
        ->toMatchArray(['widgets_seeded' => true, 'search_query' => 'new']);
});

// Widgets

test('a widget added with a blank title gets its kind title, and a given layout is kept inside the grid', function () {
    $this->actingAs($this->user, 'api')
        ->postJson("{$this->url}/widgets", ['kind' => 'battery', 'title' => '   ', 'layout' => ['x' => 10, 'y' => 3, 'w' => 6, 'h' => 99]])
        ->assertCreated()
        ->assertJsonPath('data.title', 'Battery')
        ->assertJsonPath('data.layout', ['x' => 6, 'y' => 3, 'w' => 6, 'h' => DashboardWidgetService::MAX_HEIGHT]);
});

test('every widget kind of the catalog can be added with its default size', function () {
    $this->dashboard->update(['dashboard_settings' => ['widgets_seeded' => true]]);

    foreach (DashboardWidgetService::KINDS as $kind => $defaults) {
        $this->actingAs($this->user, 'api')
            ->postJson("{$this->url}/widgets", ['kind' => $kind])
            ->assertCreated()
            ->assertJsonPath('data.kind', $kind)
            ->assertJsonPath('data.title', $defaults['title'])
            ->assertJsonPath('data.layout.w', $defaults['w'])
            ->assertJsonPath('data.layout.h', $defaults['h']);
    }

    expect(DashboardWidget::where('dashboard_id', $this->dashboard->id)->count())->toBe(count(DashboardWidgetService::KINDS));
});

test('widget settings larger than the limit are refused', function () {
    $this->actingAs($this->user, 'api')
        ->postJson("{$this->url}/widgets", ['kind' => 'text', 'settings' => ['body' => str_repeat('a', DashboardWidgetService::MAX_SETTINGS_BYTES)]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('settings');
});

test('clearing a widget title brings back its kind title and a layout change is kept inside the grid', function () {
    $widget = DashboardWidget::create(['dashboard_id' => $this->dashboard->id, 'kind' => 'clock', 'title' => 'Offices', 'layout' => ['x' => 0, 'y' => 0, 'w' => 4, 'h' => 5]]);

    $this->actingAs($this->user, 'api')
        ->patchJson("{$this->url}/widgets/{$widget->id}", ['title' => '', 'layout' => ['x' => 11, 'y' => 2, 'w' => 4, 'h' => 1]])
        ->assertOk()
        ->assertJsonPath('data.title', 'World clock')
        ->assertJsonPath('data.layout', ['x' => 8, 'y' => 2, 'w' => 4, 'h' => DashboardWidgetService::MIN_HEIGHT]);
});

test('a layout save ignores widgets that belong to another dashboard', function () {
    $other = dashboardValidationLeaf($this->workspace, 'Other', ['view_key' => WorkspaceNavigationItem::VIEW_KEY_DASHBOARD]);
    $foreign = DashboardWidget::create(['dashboard_id' => $other->id, 'kind' => 'text', 'title' => 'Foreign', 'layout' => ['x' => 0, 'y' => 0, 'w' => 4, 'h' => 5]]);
    $own = DashboardWidget::create(['dashboard_id' => $this->dashboard->id, 'kind' => 'text', 'title' => 'Own', 'layout' => ['x' => 0, 'y' => 0, 'w' => 4, 'h' => 5]]);

    $this->actingAs($this->user, 'api')
        ->putJson("{$this->url}/widgets/layout", ['layouts' => [
            ['id' => $foreign->id, 'x' => 8, 'y' => 8, 'w' => 4, 'h' => 5],
            ['id' => $own->id, 'x' => 8, 'y' => 0, 'w' => 4, 'h' => 5],
        ]])
        ->assertOk()
        ->assertJsonCount(1, 'data');

    expect($foreign->fresh()->layout)->toBe(['x' => 0, 'y' => 0, 'w' => 4, 'h' => 5])
        ->and($own->fresh()->layout)->toBe(['x' => 8, 'y' => 0, 'w' => 4, 'h' => 5]);
});

test('a layout save is validated', function () {
    $widget = DashboardWidget::create(['dashboard_id' => $this->dashboard->id, 'kind' => 'text', 'title' => 'Note', 'layout' => ['x' => 0, 'y' => 0, 'w' => 4, 'h' => 5]]);

    $this->actingAs($this->user, 'api')
        ->putJson("{$this->url}/widgets/layout", ['layouts' => [['id' => $widget->id, 'x' => -1, 'y' => 0, 'w' => 13, 'h' => 0]]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['layouts.0.x', 'layouts.0.w', 'layouts.0.h']);
});

test('a dashboard at the widget limit cannot duplicate a widget either', function () {
    $this->dashboard->update(['dashboard_settings' => ['widgets_seeded' => true]]);
    for ($index = 0; $index < DashboardWidgetService::MAX_WIDGETS; $index++) {
        $last = DashboardWidget::create(['dashboard_id' => $this->dashboard->id, 'kind' => 'text', 'title' => "Note {$index}", 'layout' => ['x' => 0, 'y' => $index * 5, 'w' => 4, 'h' => 5]]);
    }

    $this->actingAs($this->user, 'api')
        ->postJson("{$this->url}/widgets/{$last->id}/duplicate")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['kind' => 'A dashboard can have up to 30 widgets.']);
});
