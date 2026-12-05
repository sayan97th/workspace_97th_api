<?php

use App\Models\BoardColumn;
use App\Models\BoardGroup;
use App\Models\BoardItem;
use App\Models\BoardItemValue;
use App\Models\BoardView;
use App\Models\DashboardBoard;
use App\Models\DashboardWidget;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use App\Services\Dashboard\DashboardWidgetService;

function widgetTestLeaf(Workspace $workspace, string $label, array $attributes = []): WorkspaceNavigationItem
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
    $this->dashboard = widgetTestLeaf($this->workspace, 'Book Deliveries', [
        'view_key' => WorkspaceNavigationItem::VIEW_KEY_DASHBOARD,
        'created_by_id' => $this->user->id,
    ]);
});

test('a dashboard opened for the first time gets one Table widget, only once', function () {
    $this->actingAs($this->user, 'api')
        ->getJson("/api/dashboards/{$this->dashboard->id}/widgets")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.kind', 'table')
        ->assertJsonPath('data.0.layout.w', 12)
        ->assertJsonPath('can_edit', true)
        ->assertJsonPath('max_widgets', DashboardWidgetService::MAX_WIDGETS);

    DashboardWidget::query()->where('dashboard_id', $this->dashboard->id)->delete();

    $this->actingAs($this->user, 'api')
        ->getJson("/api/dashboards/{$this->dashboard->id}/widgets")
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

test('saving the dashboard filter keeps the widgets seeded flag', function () {
    $this->actingAs($this->user, 'api')->getJson("/api/dashboards/{$this->dashboard->id}/widgets")->assertOk();

    $this->actingAs($this->user, 'api')
        ->putJson("/api/dashboards/{$this->dashboard->id}/settings", ['search_query' => 'late', 'person_ids' => []])
        ->assertOk();

    expect($this->dashboard->fresh()->dashboard_settings['widgets_seeded'] ?? false)->toBeTrue();
});

test('a widget can be added under the others, renamed, configured, duplicated and deleted', function () {
    $this->actingAs($this->user, 'api')->getJson("/api/dashboards/{$this->dashboard->id}/widgets");

    $widget_id = $this->actingAs($this->user, 'api')
        ->postJson("/api/dashboards/{$this->dashboard->id}/widgets", ['kind' => 'chart'])
        ->assertCreated()
        ->assertJsonPath('data.kind', 'chart')
        ->assertJsonPath('data.title', 'Chart')
        ->assertJsonPath('data.layout.y', 12)
        ->assertJsonPath('data.layout.w', 6)
        ->json('data.id');

    $this->actingAs($this->user, 'api')
        ->patchJson("/api/dashboards/{$this->dashboard->id}/widgets/{$widget_id}", [
            'title' => 'Books by status',
            'settings' => ['chart_type' => 'pie', 'group_by' => 'status:status'],
        ])
        ->assertOk()
        ->assertJsonPath('data.title', 'Books by status')
        ->assertJsonPath('data.settings.chart_type', 'pie');

    $this->actingAs($this->user, 'api')
        ->postJson("/api/dashboards/{$this->dashboard->id}/widgets/{$widget_id}/duplicate")
        ->assertCreated()
        ->assertJsonPath('data.title', 'Books by status (copy)')
        ->assertJsonPath('data.settings.chart_type', 'pie')
        ->assertJsonPath('data.layout.y', 20);

    $this->actingAs($this->user, 'api')
        ->deleteJson("/api/dashboards/{$this->dashboard->id}/widgets/{$widget_id}")
        ->assertOk();

    expect(DashboardWidget::query()->where('dashboard_id', $this->dashboard->id)->count())->toBe(2);
});

test('unknown widget kinds are refused and a dashboard holds at most 30 widgets', function () {
    $this->actingAs($this->user, 'api')
        ->postJson("/api/dashboards/{$this->dashboard->id}/widgets", ['kind' => 'llama_farm'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('kind');

    $this->actingAs($this->user, 'api')->getJson("/api/dashboards/{$this->dashboard->id}/widgets");
    for ($index = 1; $index < DashboardWidgetService::MAX_WIDGETS; $index++) {
        DashboardWidget::create([
            'dashboard_id' => $this->dashboard->id,
            'kind' => 'text',
            'title' => "Note {$index}",
            'layout' => ['x' => 0, 'y' => $index * 5, 'w' => 4, 'h' => 5],
        ]);
    }

    $this->actingAs($this->user, 'api')
        ->postJson("/api/dashboards/{$this->dashboard->id}/widgets", ['kind' => 'numbers'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('kind');
});

test('the layout is saved in one call and kept inside the grid', function () {
    $first = DashboardWidget::create(['dashboard_id' => $this->dashboard->id, 'kind' => 'numbers', 'title' => 'Total', 'layout' => ['x' => 0, 'y' => 0, 'w' => 3, 'h' => 4]]);
    $second = DashboardWidget::create(['dashboard_id' => $this->dashboard->id, 'kind' => 'battery', 'title' => 'Progress', 'layout' => ['x' => 3, 'y' => 0, 'w' => 6, 'h' => 4]]);

    $this->actingAs($this->user, 'api')
        ->putJson("/api/dashboards/{$this->dashboard->id}/widgets/layout", ['layouts' => [
            ['id' => $first->id, 'x' => 9, 'y' => 0, 'w' => 6, 'h' => 4],
            ['id' => $second->id, 'x' => 0, 'y' => 0, 'w' => 6, 'h' => 1],
        ]])
        ->assertOk();

    expect($first->fresh()->layout)->toBe(['x' => 6, 'y' => 0, 'w' => 6, 'h' => 4])
        ->and($second->fresh()->layout)->toBe(['x' => 0, 'y' => 0, 'w' => 6, 'h' => 2]);
});

test('a widget of another dashboard cannot be changed through this one', function () {
    $other = widgetTestLeaf($this->workspace, 'Other', ['view_key' => WorkspaceNavigationItem::VIEW_KEY_DASHBOARD]);
    $widget = DashboardWidget::create(['dashboard_id' => $other->id, 'kind' => 'text', 'title' => 'Note', 'layout' => ['x' => 0, 'y' => 0, 'w' => 4, 'h' => 5]]);

    $this->actingAs($this->user, 'api')
        ->deleteJson("/api/dashboards/{$this->dashboard->id}/widgets/{$widget->id}")
        ->assertNotFound();
});

test('widget data lists the connected boards columns, tables and items with their values', function () {
    $board = widgetTestLeaf($this->workspace, 'Book Deliveries Board');
    $view = BoardView::factory()->create(['board_id' => $board->id]);
    $status = BoardColumn::factory()->create([
        'board_id' => $board->id,
        'board_view_id' => $view->id,
        'label' => 'Status',
        'type' => BoardColumn::TYPE_STATUS,
        'config' => ['options' => [['id' => 'done', 'label' => 'Done', 'color' => '#00c875']]],
    ]);
    $people = BoardColumn::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'label' => 'Owner', 'type' => BoardColumn::TYPE_PEOPLE]);
    BoardColumn::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'label' => 'Notes', 'type' => BoardColumn::TYPE_LONG_TEXT]);
    $group = BoardGroup::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'name' => 'Kids Fiction']);
    $item = BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id, 'name' => 'The Book Thief']);
    BoardItemValue::create(['item_id' => $item->id, 'column_id' => $status->id, 'value' => 'done']);
    BoardItemValue::create(['item_id' => $item->id, 'column_id' => $people->id, 'value' => [$this->user->id]]);
    BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id, 'name' => 'Archived', 'is_archived' => true]);

    DashboardBoard::create(['dashboard_id' => $this->dashboard->id, 'board_id' => $board->id, 'position' => 0]);

    $response = $this->actingAs($this->user, 'api')
        ->getJson("/api/dashboards/{$this->dashboard->id}/widget-data")
        ->assertOk()
        ->assertJsonPath('is_truncated', false)
        ->assertJsonPath('boards.0.label', 'Book Deliveries Board')
        ->assertJsonCount(2, 'boards.0.columns')
        ->assertJsonPath('boards.0.groups.0.name', 'Kids Fiction')
        ->assertJsonCount(1, 'boards.0.items')
        ->assertJsonPath('boards.0.items.0.name', 'The Book Thief')
        ->assertJsonPath("boards.0.items.0.values.{$status->id}", 'done')
        ->assertJsonPath("boards.0.items.0.values.{$people->id}", [(string) $this->user->id])
        ->assertJsonPath('people.0.id', (string) $this->user->id);

    expect($response->json('boards.0.columns.0.options.0.label'))->toBe('Done');
});

test('widget data leaves out private boards the viewer was not added to', function () {
    $owner = User::factory()->create();
    $private = widgetTestLeaf($this->workspace, 'Secret plans', [
        'board_type' => WorkspaceNavigationItem::BOARD_TYPE_PRIVATE,
        'created_by_id' => $owner->id,
    ]);
    DashboardBoard::create(['dashboard_id' => $this->dashboard->id, 'board_id' => $private->id, 'position' => 0]);

    $this->actingAs($this->user, 'api')
        ->getJson("/api/dashboards/{$this->dashboard->id}/widget-data")
        ->assertOk()
        ->assertJsonCount(0, 'boards');
});
