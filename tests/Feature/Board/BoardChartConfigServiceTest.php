<?php

use App\Models\BoardColumn;
use App\Models\BoardGroup;
use App\Models\BoardItem;
use App\Models\BoardItemValue;
use App\Models\BoardView;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use App\Services\Board\BoardChartConfigService;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The rules a Chart tab's saved config follows: column keys, Y axis series, chosen groups,
 * the saved filter, version 1 configs and what saving keeps.
 */
beforeEach(function () {
    $this->user = User::factory()->create();
    $this->workspace = Workspace::factory()->create(['name' => 'Sales']);
    $this->board = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $this->workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
        'label' => 'Pipeline',
        'created_by_id' => $this->user->id,
    ]);
    $this->main_view = BoardView::factory()->create(['board_id' => $this->board->id, 'label' => 'Main table', 'is_primary' => true, 'position' => 0]);
    $this->chart_view = BoardView::factory()->create([
        'board_id' => $this->board->id,
        'label' => 'Deals chart',
        'view_type' => 'chart',
        'is_primary' => false,
        'position' => 1,
    ]);
    $this->service = app(BoardChartConfigService::class);
});

function chartServiceColumn(object $test, string $label, string $type): BoardColumn
{
    return BoardColumn::factory()->create([
        'board_id' => $test->board->id,
        'board_view_id' => $test->main_view->id,
        'label' => $label,
        'type' => $type,
    ]);
}

function chartServiceGroup(object $test, string $name, int $position): BoardGroup
{
    return BoardGroup::factory()->create([
        'board_id' => $test->board->id,
        'board_view_id' => $test->main_view->id,
        'name' => $name,
        'position' => $position,
    ]);
}

/**
 * @param  array<int, array{0: BoardColumn, 1: mixed}>  $values
 */
function chartServiceItem(object $test, BoardGroup $group, string $name, array $values = []): BoardItem
{
    $item = BoardItem::factory()->create(['board_id' => $test->board->id, 'group_id' => $group->id, 'name' => $name]);
    foreach ($values as [$column, $value]) {
        BoardItemValue::create(['item_id' => $item->id, 'column_id' => $column->id, 'value' => $value]);
    }

    return $item;
}

test('a column key is the type and the trimmed lowercase label', function () {
    $column = chartServiceColumn($this, '  Deal Value ', BoardColumn::TYPE_NUMBER);

    expect(BoardChartConfigService::columnKey($column))->toBe('number:deal value');
});

test('a column key finds its column, and a type list narrows the match', function () {
    $amount = chartServiceColumn($this, 'Amount', BoardColumn::TYPE_NUMBER);
    $notes = chartServiceColumn($this, 'Amount', BoardColumn::TYPE_TEXT);
    $columns = collect([$amount, $notes]);

    expect(BoardChartConfigService::columnForKey($columns, 'number:amount')?->id)->toBe($amount->id)
        ->and(BoardChartConfigService::columnForKey($columns, 'text:amount')?->id)->toBe($notes->id)
        ->and(BoardChartConfigService::columnForKey($columns, 'text:amount', [BoardColumn::TYPE_NUMBER]))->toBeNull()
        ->and(BoardChartConfigService::columnForKey($columns, 'number:missing'))->toBeNull()
        ->and(BoardChartConfigService::columnForKey($columns, ''))->toBeNull()
        ->and(BoardChartConfigService::columnForKey($columns, null))->toBeNull();
});

test('widget settings only exist on a version 2 config', function () {
    expect(BoardChartConfigService::widgetSettings(null))->toBeNull()
        ->and(BoardChartConfigService::widgetSettings(['chart_type' => 'bar']))->toBeNull()
        ->and(BoardChartConfigService::widgetSettings(['version' => 2]))->toBeNull()
        ->and(BoardChartConfigService::widgetSettings(['version' => 1, 'widget' => ['x_axis' => 'status:stage']]))->toBeNull()
        ->and(BoardChartConfigService::widgetSettings(['version' => 2, 'widget' => ['x_axis' => 'status:stage']]))->toBe(['x_axis' => 'status:stage']);
});

test('no chosen group keeps every item, and picks of other boards are ignored', function () {
    $won = chartServiceGroup($this, 'Won', 0);
    $lost = chartServiceGroup($this, 'Lost', 1);
    $items = collect([
        chartServiceItem($this, $won, 'Acme'),
        chartServiceItem($this, $lost, 'Globex'),
        chartServiceItem($this, $lost, 'Initech'),
    ]);
    $board_id = $this->board->id;

    $names = fn (?array $group_ids, ?int $top_group_id = null) => BoardChartConfigService::filterGroups($items, $group_ids, $board_id, $top_group_id)
        ->pluck('name')
        ->all();

    expect($names(null))->toBe(['Acme', 'Globex', 'Initech'])
        ->and($names([]))->toBe(['Acme', 'Globex', 'Initech'])
        ->and($names(["{$board_id}:{$lost->id}"]))->toBe(['Globex', 'Initech'])
        ->and($names(['999999:'.$won->id]))->toBe([])
        ->and($names(['not a key']))->toBe([]);
});

test('the top group pick follows whichever group is first on the board', function () {
    $won = chartServiceGroup($this, 'Won', 0);
    $lost = chartServiceGroup($this, 'Lost', 1);
    $items = collect([chartServiceItem($this, $won, 'Acme'), chartServiceItem($this, $lost, 'Globex')]);
    $top_key = "{$this->board->id}:".BoardChartConfigService::TOP_GROUP;

    expect(BoardChartConfigService::filterGroups($items, [$top_key], $this->board->id, $won->id)->pluck('name')->all())->toBe(['Acme'])
        ->and(BoardChartConfigService::filterGroups($items, [$top_key], $this->board->id, $lost->id)->pluck('name')->all())->toBe(['Globex'])
        ->and(BoardChartConfigService::filterGroups($items, [$top_key], $this->board->id, null)->all())->toBe([]);
});

test('Y axis series keep their function, label and color, number and rating columns only', function () {
    $amount = chartServiceColumn($this, 'Amount', BoardColumn::TYPE_NUMBER);
    $score = chartServiceColumn($this, 'Score', BoardColumn::TYPE_RATING);
    $notes = chartServiceColumn($this, 'Notes', BoardColumn::TYPE_TEXT);
    $columns = collect([$amount, $score, $notes]);

    $measures = BoardChartConfigService::measures(['y_columns' => [
        ['column' => 'number:amount', 'aggregate' => 'sum', 'label' => '  Revenue  ', 'color' => '#579bfc'],
        ['column' => 'rating:score', 'aggregate' => 'average', 'label' => '   '],
        ['column' => 'text:notes', 'aggregate' => 'sum'],
        ['column' => 'number:gone', 'aggregate' => 'max'],
        ['column' => BoardChartConfigService::COUNT_SERIES, 'aggregate' => 'sum'],
    ]], $columns);

    expect($measures)->toBe([
        ['aggregate_fn' => 'sum', 'value_column_id' => (string) $amount->id, 'label' => 'Revenue', 'color' => '#579bfc'],
        ['aggregate_fn' => 'average', 'value_column_id' => (string) $score->id, 'label' => null, 'color' => null],
        ['aggregate_fn' => 'count', 'value_column_id' => null, 'label' => null, 'color' => null],
    ]);
});

test('an unknown function counts items and nothing usable falls back to one count series', function () {
    $amount = chartServiceColumn($this, 'Amount', BoardColumn::TYPE_NUMBER);
    $columns = collect([$amount]);
    $count = ['aggregate_fn' => 'count', 'value_column_id' => null, 'label' => null, 'color' => null];

    expect(BoardChartConfigService::measures(['y_columns' => [['column' => 'number:amount', 'aggregate' => 'mode']]], $columns))->toBe([$count])
        ->and(BoardChartConfigService::measures(['y_columns' => [['column' => 'number:gone', 'aggregate' => 'sum']]], $columns))->toBe([$count])
        ->and(BoardChartConfigService::measures([], $columns))->toBe([$count]);
});

test('settings without Y axis columns read the single aggregate and value column', function () {
    $amount = chartServiceColumn($this, 'Amount', BoardColumn::TYPE_NUMBER);

    expect(BoardChartConfigService::measures(['aggregate' => 'median', 'value_column' => 'number:amount'], collect([$amount])))
        ->toBe([['aggregate_fn' => 'median', 'value_column_id' => (string) $amount->id, 'label' => null, 'color' => null]]);
});

test('a chart never draws more than the maximum number of series', function () {
    $entries = array_fill(0, BoardChartConfigService::MAX_SERIES + 3, ['column' => BoardChartConfigService::COUNT_SERIES, 'aggregate' => 'count']);

    expect(BoardChartConfigService::measures(['y_columns' => $entries], collect()))->toHaveCount(BoardChartConfigService::MAX_SERIES);
});

test('a new chart tab starts as a bar chart by month with labels on', function () {
    expect(BoardChartConfigService::starterWidgetSettings($this->chart_view))->toBe([
        'chart_type' => 'bar',
        'date_bucket' => 'month',
        'show_labels' => true,
        'show_empty_values' => false,
        'sort_by' => 'default',
    ]);

    $this->chart_view->update(['chart_config' => ['chart_type' => 'radar']]);
    expect(BoardChartConfigService::starterWidgetSettings($this->chart_view->fresh())['chart_type'])->toBe('bar');

    $this->chart_view->update(['chart_config' => ['chart_type' => 'donut']]);
    expect(BoardChartConfigService::starterWidgetSettings($this->chart_view->fresh())['chart_type'])->toBe('donut');
});

test('a version 2 tab starts from its saved settings over the defaults', function () {
    $this->chart_view->update(['chart_config' => [
        'version' => 2,
        'chart_type' => 'line',
        'widget' => ['chart_type' => 'line', 'x_axis' => 'status:stage', 'show_labels' => false],
    ]]);

    expect(BoardChartConfigService::starterWidgetSettings($this->chart_view->fresh()))
        ->toMatchArray(['chart_type' => 'line', 'x_axis' => 'status:stage', 'show_labels' => false, 'date_bucket' => 'month']);
});

test('a version 1 count chart grouped by group keeps counting items', function () {
    $this->chart_view->update(['chart_config' => [
        'chart_type' => 'pie',
        'group_by_column_id' => '__group__',
        'aggregate_fn' => 'count',
        'date_bucket' => 'quarter',
    ]]);

    expect(BoardChartConfigService::starterWidgetSettings($this->chart_view->fresh()))->toMatchArray([
        'chart_type' => 'pie',
        'x_axis' => '__group__',
        'split_by' => null,
        'date_bucket' => 'month',
        'aggregate' => 'count',
        'value_column' => null,
        'y_columns' => [['column' => BoardChartConfigService::COUNT_SERIES, 'aggregate' => 'count']],
    ]);
});

test('a version 1 sum over a deleted column becomes a count', function () {
    $stage = chartServiceColumn($this, 'Stage', BoardColumn::TYPE_STATUS);
    $this->chart_view->update(['chart_config' => [
        'group_by_column_id' => (string) $stage->id,
        'aggregate_fn' => 'sum',
        'value_column_id' => '987654',
    ]]);

    expect(BoardChartConfigService::starterWidgetSettings($this->chart_view->fresh()))->toMatchArray([
        'x_axis' => 'status:stage',
        'aggregate' => 'count',
        'y_columns' => [['column' => BoardChartConfigService::COUNT_SERIES, 'aggregate' => 'count']],
    ]);
});

test('the saved filter matches item names, assigned people and board rules', function () {
    $owner = chartServiceColumn($this, 'Owner', BoardColumn::TYPE_PEOPLE);
    $close = chartServiceColumn($this, 'Close date', BoardColumn::TYPE_DATE);
    $group = chartServiceGroup($this, 'Open', 0);
    $jamie = User::factory()->create();
    $rachel = User::factory()->create();
    $today = Carbon::today()->toDateString();
    $last_year = Carbon::today()->subYear()->toDateString();

    chartServiceItem($this, $group, 'Acme renewal', [[$owner, [$jamie->id]], [$close, $today]]);
    chartServiceItem($this, $group, 'Acme upsell', [[$owner, [$rachel->id]], [$close, $last_year]]);
    chartServiceItem($this, $group, 'Globex', [[$close, $today]]);

    $items = BoardItem::query()->where('board_id', $this->board->id)->with('values')->get();
    $columns = collect([$owner, $close]);
    $names = fn (array $filter) => BoardChartConfigService::filterItems($items, $columns, $filter, $this->board->id, $this->user->id)
        ->pluck('name')
        ->sort()
        ->values()
        ->all();

    expect($names([]))->toBe(['Acme renewal', 'Acme upsell', 'Globex'])
        ->and($names(['search_query' => '  ACME ']))->toBe(['Acme renewal', 'Acme upsell'])
        ->and($names(['person_ids' => [$rachel->id]]))->toBe(['Acme upsell'])
        ->and($names(['search_query' => 'globex', 'person_ids' => [$jamie->id]]))->toBe([])
        ->and($names(['board_filters' => [(string) $this->board->id => [
            'advanced_filter_rows' => [['id' => 'r1', 'column_id' => (string) $close->id, 'condition' => 'is', 'value' => 'today']],
        ]]]))->toBe(['Acme renewal', 'Globex'])
        // Rules saved for another board never narrow this one.
        ->and($names(['board_filters' => ['999999' => [
            'advanced_filter_rows' => [['id' => 'r1', 'column_id' => (string) $close->id, 'condition' => 'is', 'value' => 'today']],
        ]]]))->toBe(['Acme renewal', 'Acme upsell', 'Globex']);
});

test('saving keeps version 1 keys, trims Y axis columns and stores an empty filter by default', function () {
    $this->chart_view->update(['chart_config' => ['chart_type' => 'line', 'group_by_column_id' => '__group__']]);

    $config = $this->service->save($this->board, $this->chart_view->fresh(), [
        'x_axis' => 'status:stage',
        'y_columns' => array_fill(0, BoardChartConfigService::MAX_SERIES + 2, ['column' => BoardChartConfigService::COUNT_SERIES, 'aggregate' => 'count']),
    ], null);

    expect($config['version'])->toBe(BoardChartConfigService::VERSION)
        ->and($config['group_by_column_id'])->toBe('__group__')
        // No chart type in the settings keeps the one saved before.
        ->and($config['chart_type'])->toBe('line')
        ->and($config['widget']['y_columns'])->toHaveCount(BoardChartConfigService::MAX_SERIES)
        ->and($config['filter'])->toBe(['search_query' => '', 'person_ids' => [], 'board_filters' => []])
        ->and($this->chart_view->fresh()->chart_config)->toEqual($config);
});

test('saving without a filter keeps the filter saved before', function () {
    $this->service->save($this->board, $this->chart_view, ['chart_type' => 'bar'], ['search_query' => ' renewal ', 'person_ids' => [5, '5', 7]]);
    $config = $this->service->save($this->board, $this->chart_view->fresh(), ['chart_type' => 'pie'], null);

    expect($config['chart_type'])->toBe('pie')
        ->and($config['filter']['search_query'])->toBe('renewal')
        ->and($config['filter']['person_ids'])->toBe(['5', '7']);
});

test('chart settings over the size limit are refused and nothing is saved', function () {
    $this->chart_view->update(['chart_config' => ['version' => 2, 'chart_type' => 'bar', 'widget' => ['x_axis' => 'status:stage']]]);

    expect(fn () => $this->service->save($this->board, $this->chart_view->fresh(), ['benchmark_label' => str_repeat('a', 17000)], null))
        ->toThrow(ValidationException::class, 'These chart settings are too large.');

    expect($this->chart_view->fresh()->chart_config['widget'])->toBe(['x_axis' => 'status:stage']);
});

test('the filter the page reads has defaults when none was saved', function () {
    expect($this->service->presentFilter($this->chart_view))->toEqual([
        'search_query' => '',
        'person_ids' => [],
        'board_filters' => (object) [],
    ]);
});
