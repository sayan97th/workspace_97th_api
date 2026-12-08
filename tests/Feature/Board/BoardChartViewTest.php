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
