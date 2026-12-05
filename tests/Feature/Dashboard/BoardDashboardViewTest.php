<?php

use App\Models\BoardColumn;
use App\Models\BoardGroup;
use App\Models\BoardItem;
use App\Models\BoardItemValue;
use App\Models\BoardView;
use App\Models\DashboardWidget;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->workspace = Workspace::factory()->create(['name' => 'Fulfillment']);
    $this->board = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $this->workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
        'label' => 'Book Deliveries',
        'created_by_id' => $this->user->id,
    ]);
    $this->main_view = BoardView::factory()->create(['board_id' => $this->board->id, 'label' => 'Main table', 'is_primary' => true, 'position' => 0]);
    $this->dashboard_view = BoardView::factory()->create([
        'board_id' => $this->board->id,
        'label' => 'Dashboard',
        'view_type' => 'dashboard',
        'is_primary' => false,
        'position' => 1,
    ]);
    $this->base_url = "/api/boards/{$this->board->id}/views/{$this->dashboard_view->id}/dashboard";
});

test('a board dashboard tab opened for the first time gets starter widgets, only once', function () {
    $this->actingAs($this->user, 'api')
        ->getJson($this->base_url)
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.kind', 'numbers')
        ->assertJsonPath('data.1.kind', 'battery')
        ->assertJsonPath('data.2.kind', 'chart')
        ->assertJsonPath('can_edit', true)
        ->assertJsonPath('settings.search_query', '');

    DashboardWidget::query()->where('board_view_id', $this->dashboard_view->id)->delete();

    $this->actingAs($this->user, 'api')
        ->getJson($this->base_url)
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

test('widgets on a board dashboard tab can be added, configured, duplicated, moved and deleted', function () {
    $this->actingAs($this->user, 'api')->getJson($this->base_url)->assertOk();

    $widget_id = $this->actingAs($this->user, 'api')
        ->postJson("{$this->base_url}/widgets", ['kind' => 'calendar'])
        ->assertCreated()
        ->assertJsonPath('data.kind', 'calendar')
        ->json('data.id');

    $this->actingAs($this->user, 'api')
        ->patchJson("{$this->base_url}/widgets/{$widget_id}", ['title' => 'Deadlines'])
        ->assertOk()
        ->assertJsonPath('data.title', 'Deadlines');

    $this->actingAs($this->user, 'api')
        ->postJson("{$this->base_url}/widgets/{$widget_id}/duplicate")
        ->assertCreated()
        ->assertJsonPath('data.title', 'Deadlines (copy)');

    $this->actingAs($this->user, 'api')
        ->putJson("{$this->base_url}/widgets/layout", ['layouts' => [['id' => $widget_id, 'x' => 0, 'y' => 0, 'w' => 6, 'h' => 6]]])
        ->assertOk();

    expect(DashboardWidget::find($widget_id)->layout)->toBe(['x' => 0, 'y' => 0, 'w' => 6, 'h' => 6]);

    $this->actingAs($this->user, 'api')->deleteJson("{$this->base_url}/widgets/{$widget_id}")->assertOk();

    expect(DashboardWidget::query()->where('board_view_id', $this->dashboard_view->id)->count())->toBe(4);
});

test('widget data of a board dashboard tab reads only that board main table', function () {
    $status = BoardColumn::factory()->create([
        'board_id' => $this->board->id,
        'board_view_id' => $this->main_view->id,
        'label' => 'Status',
        'type' => BoardColumn::TYPE_STATUS,
        'config' => ['options' => [['id' => 'done', 'label' => 'Done', 'color' => '#00c875']]],
    ]);
    $group = BoardGroup::factory()->create(['board_id' => $this->board->id, 'board_view_id' => $this->main_view->id, 'name' => 'Kids Fiction']);
    $item = BoardItem::factory()->create(['board_id' => $this->board->id, 'group_id' => $group->id, 'name' => 'The Book Thief']);
    BoardItemValue::create(['item_id' => $item->id, 'column_id' => $status->id, 'value' => 'done']);

    $this->actingAs($this->user, 'api')
        ->getJson("{$this->base_url}/widget-data")
        ->assertOk()
        ->assertJsonCount(1, 'boards')
        ->assertJsonPath('boards.0.id', $this->board->id)
        ->assertJsonPath('boards.0.items.0.name', 'The Book Thief')
        ->assertJsonPath("boards.0.items.0.values.{$status->id}", 'done');
});

test('the saved filter keeps only this board filters and the seeded flag', function () {
    $this->actingAs($this->user, 'api')->getJson($this->base_url)->assertOk();

    $this->actingAs($this->user, 'api')
        ->putJson("{$this->base_url}/settings", [
            'search_query' => ' late ',
            'person_ids' => [(string) $this->user->id],
            'board_filters' => [
                (string) $this->board->id => ['quick_filter_selections' => ['__group__' => ['1']]],
                '999' => ['quick_filter_selections' => ['__group__' => ['2']]],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('settings.search_query', 'late');

    $config = $this->dashboard_view->fresh()->dashboard_config;
    expect($config['widgets_seeded'])->toBeTrue()
        ->and(array_map('strval', array_keys($config['board_filters'])))->toBe([(string) $this->board->id]);
});

test('a widget of another tab cannot be changed through this one, and other tab kinds are refused', function () {
    $other = BoardView::factory()->create(['board_id' => $this->board->id, 'view_type' => 'dashboard', 'is_primary' => false]);
    $widget = DashboardWidget::create(['board_view_id' => $other->id, 'kind' => 'text', 'title' => 'Note', 'layout' => ['x' => 0, 'y' => 0, 'w' => 4, 'h' => 5]]);

    $this->actingAs($this->user, 'api')
        ->deleteJson("{$this->base_url}/widgets/{$widget->id}")
        ->assertNotFound();

    $this->actingAs($this->user, 'api')
        ->getJson("/api/boards/{$this->board->id}/views/{$this->main_view->id}/dashboard")
        ->assertUnprocessable();
});

test('a locked dashboard tab refuses widget changes', function () {
    $this->dashboard_view->update(['is_locked' => true]);

    $this->actingAs($this->user, 'api')->getJson($this->base_url)->assertOk()->assertJsonPath('can_edit', false);

    $this->actingAs($this->user, 'api')
        ->postJson("{$this->base_url}/widgets", ['kind' => 'numbers'])
        ->assertStatus(423);
});

test('duplicating a dashboard tab copies its widgets', function () {
    $this->actingAs($this->user, 'api')->getJson($this->base_url)->assertOk();

    $copy_id = $this->actingAs($this->user, 'api')
        ->postJson("/api/boards/{$this->board->id}/views/{$this->dashboard_view->id}/duplicate")
        ->assertCreated()
        ->json('view.id');

    expect(DashboardWidget::query()->where('board_view_id', $copy_id)->pluck('kind')->all())->toBe(['numbers', 'battery', 'chart']);
});
