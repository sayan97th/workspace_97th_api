<?php

use App\Models\BoardColumn;
use App\Models\BoardGroup;
use App\Models\BoardItem;
use App\Models\BoardItemValue;
use App\Models\BoardView;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use Illuminate\Support\Carbon;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->workspace = Workspace::factory()->create(['name' => 'Design']);
    $this->board = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $this->workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
        'label' => 'Design requests',
        'created_by_id' => $this->user->id,
    ]);
    $this->main_view = BoardView::factory()->create(['board_id' => $this->board->id, 'label' => 'Main table', 'is_primary' => true, 'position' => 0]);
    $this->chart_view = BoardView::factory()->create([
        'board_id' => $this->board->id,
        'label' => 'Workload',
        'view_type' => 'chart',
        'is_primary' => false,
        'position' => 1,
    ]);
    $this->base_url = "/api/boards/{$this->board->id}/views/{$this->chart_view->id}/chart";
});

/**
 * The Design team's workload board: Designer, Due, Estimate and Actual, with one task due next
 * week, one without a designer and one without an Actual.
 */
function seedWorkloadBoard(object $test): array
{
    $column = fn (string $label, string $type) => BoardColumn::factory()->create([
        'board_id' => $test->board->id,
        'board_view_id' => $test->main_view->id,
        'label' => $label,
        'type' => $type,
    ]);
    $designer = $column('Designer', BoardColumn::TYPE_PEOPLE);
    $due = $column('Due', BoardColumn::TYPE_DATE);
    $estimate = $column('Estimate', BoardColumn::TYPE_NUMBER);
    $actual = $column('Actual', BoardColumn::TYPE_NUMBER);
    $group = BoardGroup::factory()->create(['board_id' => $test->board->id, 'board_view_id' => $test->main_view->id, 'name' => 'Tasks']);

    $jamie = User::factory()->create(['first_name' => 'Jamie', 'last_name' => 'Stone']);
    $rachel = User::factory()->create(['first_name' => 'Rachel', 'last_name' => 'Tonkovich']);
    $this_week = Carbon::today()->startOfWeek(Carbon::MONDAY)->addDay()->toDateString();
    $next_week = Carbon::today()->startOfWeek(Carbon::MONDAY)->addWeek()->addDay()->toDateString();

    $rows = [
        ['Task A', [$jamie->id], $this_week, 10, 8],
        ['Task B', [$jamie->id], $this_week, 20, 25],
        ['Task C', [$rachel->id], $this_week, 30, 35],
        ['Task D', [$rachel->id], $next_week, 40, 45],
        ['Task E', null, $this_week, 15, 12],
        ['Task F', [$rachel->id], $this_week, 5, null],
    ];
    foreach ($rows as [$name, $people, $date, $hours, $spent]) {
        $item = BoardItem::factory()->create(['board_id' => $test->board->id, 'group_id' => $group->id, 'name' => $name]);
        foreach ([[$designer, $people], [$due, $date], [$estimate, $hours], [$actual, $spent]] as [$target, $value]) {
            if ($value !== null) {
                BoardItemValue::create(['item_id' => $item->id, 'column_id' => $target->id, 'value' => $value]);
            }
        }
    }

    return compact('designer', 'due', 'estimate', 'actual');
}

test('a new chart tab has no saved settings yet and can be edited', function () {
    $this->actingAs($this->user, 'api')
        ->getJson($this->base_url)
        ->assertOk()
        ->assertJsonPath('can_edit', true)
        ->assertJsonPath('filter.search_query', '')
        ->assertJsonPath('filter.person_ids', []);
});

test('chart widget data reads the board main table', function () {
    seedWorkloadBoard($this);

    $this->actingAs($this->user, 'api')
        ->getJson("{$this->base_url}/widget-data")
        ->assertOk()
        ->assertJsonCount(1, 'boards')
        ->assertJsonPath('boards.0.id', $this->board->id)
        ->assertJsonCount(6, 'boards.0.items');
});

test('saving keeps the settings as version 2 and only this board filter', function () {
    $columns = seedWorkloadBoard($this);

    $this->actingAs($this->user, 'api')
        ->putJson($this->base_url, [
            'settings' => [
                'chart_type' => 'bar',
                'x_axis' => 'people:designer',
                'y_axis_mode' => 'all_at_once',
                'y_columns' => [
                    ['column' => 'number:estimate', 'aggregate' => 'sum', 'color' => '#579bfc'],
                    ['column' => 'number:actual', 'aggregate' => 'sum'],
                ],
                'show_empty_values' => false,
            ],
            'filter' => [
                'search_query' => '',
                'person_ids' => [],
                'board_filters' => [
                    (string) $this->board->id => [
                        'advanced_filter_rows' => [['id' => 'r1', 'column_id' => (string) $columns['due']->id, 'condition' => 'is', 'value' => 'this_week']],
                        'advanced_filter_operator' => 'and',
                    ],
                    '999' => ['quick_filter_selections' => ['__group__' => ['2']]],
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('config.version', 2)
        ->assertJsonPath('config.chart_type', 'bar')
        ->assertJsonPath('config.widget.y_columns.1.column', 'number:actual');

    $config = $this->chart_view->fresh()->chart_config;
    expect(array_map('strval', array_keys($config['filter']['board_filters'])))->toBe([(string) $this->board->id]);
});

test('a version 2 chart compares Estimate and Actual this week, without a No value bar', function () {
    $columns = seedWorkloadBoard($this);
    $this->chart_view->update(['chart_config' => [
        'version' => 2,
        'chart_type' => 'bar',
        'widget' => [
            'x_axis' => 'people:designer',
            'y_columns' => [
                ['column' => 'number:estimate', 'aggregate' => 'sum'],
                ['column' => 'number:actual', 'aggregate' => 'sum'],
            ],
        ],
        'filter' => [
            'search_query' => '',
            'person_ids' => [],
            'board_filters' => [(string) $this->board->id => [
                'quick_filter_selections' => [],
                'advanced_filter_rows' => [['id' => 'r1', 'column_id' => (string) $columns['due']->id, 'condition' => 'is', 'value' => 'this_week']],
                'advanced_filter_operator' => 'and',
            ]],
        ],
    ]]);

    $response = $this->actingAs($this->user, 'api')
        ->getJson("/api/boards/{$this->board->id}/views/{$this->chart_view->id}/chart-data")
        ->assertOk();

    // Bars keyed by designer, categories follow item order on the board.
    $labels = collect($response->json('categories'))->pluck('label')->all();
    $bars = fn (int $series) => array_combine($labels, $response->json("series.{$series}.data"));

    expect($labels)->toEqualCanonicalizing(['Jamie Stone', 'Rachel Tonkovich'])
        ->and(collect($response->json('series'))->pluck('name')->all())->toBe(['Estimate', 'Actual'])
        // Task D is next week, Task E has no designer, Task F has no Actual but keeps its Estimate.
        ->and($bars(0))->toEqual(['Jamie Stone' => 30, 'Rachel Tonkovich' => 35])
        ->and($bars(1))->toEqual(['Jamie Stone' => 33, 'Rachel Tonkovich' => 35]);
});

test('funnel, customization, benchmark and chosen groups are saved', function () {
    seedWorkloadBoard($this);

    $this->actingAs($this->user, 'api')
        ->putJson($this->base_url, [
            'settings' => [
                'chart_type' => 'funnel',
                'x_axis' => 'status:stage',
                'y_columns' => [['column' => 'number:estimate', 'aggregate' => 'median']],
                'funnel_order' => ['new', 'discovery', 'won'],
                'funnel_hidden' => ['discovery'],
                'funnel_color_mode' => 'status',
                'group_ids' => ["{$this->board->id}:__top__"],
                'category_styles' => ['new' => ['label' => 'Fresh', 'color' => '#00c875']],
                'category_order' => ['won', 'new'],
                'is_cumulative' => true,
                'benchmark_value' => 35.5,
                'benchmark_label' => 'Capacity',
            ],
        ])
        ->assertOk()
        ->assertJsonPath('config.chart_type', 'funnel')
        ->assertJsonPath('config.widget.funnel_hidden.0', 'discovery')
        ->assertJsonPath('config.widget.category_styles.new.label', 'Fresh')
        ->assertJsonPath('config.widget.benchmark_value', 35.5);
});

test('invalid customization settings are refused', function () {
    $this->actingAs($this->user, 'api')
        ->putJson($this->base_url, ['settings' => [
            'funnel_color_mode' => 'rainbow',
            'category_styles' => ['new' => ['color' => 'red']],
            'benchmark_value' => 'lots',
        ]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['settings.funnel_color_mode', 'settings.category_styles.new.color', 'settings.benchmark_value']);
});

test('the Home preview only counts the chosen groups', function () {
    $columns = seedWorkloadBoard($this);
    $other = BoardGroup::factory()->create(['board_id' => $this->board->id, 'board_view_id' => $this->main_view->id, 'name' => 'Backlog', 'position' => 5]);
    $item = BoardItem::factory()->create(['board_id' => $this->board->id, 'group_id' => $other->id, 'name' => 'Task G']);
    BoardItemValue::create(['item_id' => $item->id, 'column_id' => $columns['estimate']->id, 'value' => 100]);
    BoardItemValue::create(['item_id' => $item->id, 'column_id' => $columns['designer']->id, 'value' => [$this->user->id]]);

    $this->chart_view->update(['chart_config' => [
        'version' => 2,
        'chart_type' => 'bar',
        'widget' => [
            'x_axis' => 'people:designer',
            'y_columns' => [['column' => 'number:estimate', 'aggregate' => 'sum']],
            'group_ids' => ["{$this->board->id}:{$other->id}"],
        ],
    ]]);

    $response = $this->actingAs($this->user, 'api')
        ->getJson("/api/boards/{$this->board->id}/views/{$this->chart_view->id}/chart-data")
        ->assertOk();

    expect($response->json('series.0.data'))->toEqual([100]);
});

test('invalid chart settings are refused', function () {
    $this->actingAs($this->user, 'api')
        ->putJson($this->base_url, ['settings' => ['y_columns' => [['column' => 'number:estimate', 'aggregate' => 'mode']]]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['settings.y_columns.0.aggregate']);

    $too_many = array_fill(0, 7, ['column' => '__count__', 'aggregate' => 'count']);
    $this->actingAs($this->user, 'api')
        ->putJson($this->base_url, ['settings' => ['y_columns' => $too_many]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['settings.y_columns']);
});

test('a locked chart tab refuses changes and other tab kinds are refused', function () {
    $this->chart_view->update(['is_locked' => true]);

    $this->actingAs($this->user, 'api')->getJson($this->base_url)->assertOk()->assertJsonPath('can_edit', false);
    $this->actingAs($this->user, 'api')->putJson($this->base_url, ['settings' => ['chart_type' => 'line']])->assertStatus(423);

    $this->actingAs($this->user, 'api')
        ->getJson("/api/boards/{$this->board->id}/views/{$this->main_view->id}/chart")
        ->assertUnprocessable();
});

test('a chart tab is a widgets view that starts with one Chart widget carrying its saved chart', function () {
    $columns = seedWorkloadBoard($this);
    $this->chart_view->update(['chart_config' => [
        'version' => 2,
        'chart_type' => 'bar',
        'widget' => ['x_axis' => 'people:designer', 'y_columns' => [['column' => 'number:estimate', 'aggregate' => 'sum'], ['column' => 'number:actual', 'aggregate' => 'sum']]],
        'filter' => [
            'search_query' => '',
            'person_ids' => [],
            'board_filters' => [(string) $this->board->id => ['advanced_filter_rows' => [['id' => 'r1', 'column_id' => (string) $columns['due']->id, 'condition' => 'is', 'value' => 'this_week']]]],
        ],
    ]]);
    $dashboard_url = "/api/boards/{$this->board->id}/views/{$this->chart_view->id}/dashboard";

    $response = $this->actingAs($this->user, 'api')->getJson($dashboard_url)->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.kind', 'chart')
        ->assertJsonPath('data.0.layout.w', 12)
        ->assertJsonPath('data.0.settings.x_axis', 'people:designer')
        ->assertJsonPath('data.0.settings.y_columns.1.column', 'number:actual')
        ->assertJsonPath('can_edit', true);
    expect($response->json("settings.board_filters.{$this->board->id}.advanced_filter_rows.0.value"))->toBe('this_week');

    // Opening it again never seeds twice, and widgets can be added next to the chart.
    $this->actingAs($this->user, 'api')->getJson($dashboard_url)->assertJsonCount(1, 'data');
    $this->actingAs($this->user, 'api')->postJson("{$dashboard_url}/widgets", ['kind' => 'numbers'])->assertCreated();
    $this->actingAs($this->user, 'api')->getJson("{$dashboard_url}/widget-data")->assertOk()->assertJsonCount(6, 'boards.0.items');
});

test('a version 1 chart tab becomes a Chart widget with column keys', function () {
    $columns = seedWorkloadBoard($this);
    $this->chart_view->update(['chart_config' => [
        'chart_type' => 'line',
        'source_view_id' => $this->main_view->id,
        'group_by_column_id' => (string) $columns['designer']->id,
        'split_by_column_id' => null,
        'aggregate_fn' => 'sum',
        'value_column_id' => (string) $columns['estimate']->id,
        'date_bucket' => 'week',
    ]]);

    $this->actingAs($this->user, 'api')
        ->getJson("/api/boards/{$this->board->id}/views/{$this->chart_view->id}/dashboard")
        ->assertOk()
        ->assertJsonPath('data.0.settings.chart_type', 'line')
        ->assertJsonPath('data.0.settings.x_axis', 'people:designer')
        ->assertJsonPath('data.0.settings.y_columns.0.column', 'number:estimate')
        ->assertJsonPath('data.0.settings.date_bucket', 'week');
});

test('the Home preview follows the chart widget once the tab holds widgets', function () {
    seedWorkloadBoard($this);
    $this->actingAs($this->user, 'api')->getJson("/api/boards/{$this->board->id}/views/{$this->chart_view->id}/dashboard")->assertOk();
    $widget = $this->chart_view->dashboardWidgets()->first();
    $widget->update(['settings' => ['chart_type' => 'pie', 'x_axis' => 'people:designer', 'y_columns' => [['column' => 'number:estimate', 'aggregate' => 'sum']]]]);

    $response = $this->actingAs($this->user, 'api')
        ->getJson("/api/boards/{$this->board->id}/views/{$this->chart_view->id}/chart-data")
        ->assertOk()
        ->assertJsonPath('config.chart_type', 'pie');
    expect(array_sum($response->json('series.0.data')))->toEqual(105);
});

test('gallery chart types, benchmark lines, top items and table columns are saved', function () {
    $this->actingAs($this->user, 'api')
        ->putJson($this->base_url, ['settings' => [
            'chart_type' => 'stacked_column_100',
            'benchmarks' => [['value' => 40, 'label' => 'Capacity', 'color' => '#e2445c'], ['value' => null]],
            'category_limit' => ['mode' => 'top', 'count' => 5],
            'table_columns' => ['__name__', 'people:designer'],
        ]])
        ->assertOk()
        ->assertJsonPath('config.chart_type', 'stacked_column_100')
        ->assertJsonPath('config.widget.benchmarks.0.label', 'Capacity')
        ->assertJsonPath('config.widget.category_limit.count', 5);

    $this->actingAs($this->user, 'api')
        ->putJson($this->base_url, ['settings' => [
            'chart_type' => 'radar',
            'benchmarks' => array_fill(0, 6, ['value' => 1]),
            'category_limit' => ['mode' => 'middle', 'count' => 0],
        ]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['settings.chart_type', 'settings.benchmarks', 'settings.category_limit.mode', 'settings.category_limit.count']);
});

test('the Home preview draws gallery types with the closest shape', function () {
    seedWorkloadBoard($this);
    $this->chart_view->update(['chart_config' => ['version' => 2, 'chart_type' => 'stacked_area', 'widget' => ['chart_type' => 'stacked_area', 'x_axis' => 'people:designer']]]);

    $this->actingAs($this->user, 'api')
        ->getJson("/api/boards/{$this->board->id}/views/{$this->chart_view->id}/chart-data")
        ->assertOk()
        ->assertJsonPath('config.chart_type', 'line');
});
