<?php

namespace App\Services\Board;

use App\Models\BoardColumn;
use App\Models\BoardItem;
use App\Models\BoardView;
use App\Models\WorkspaceNavigationItem;
use App\Services\Dashboard\DashboardBoardService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * A Chart tab's saved configuration (`board_views.chart_config`).
 *
 * Version 2 (multi series charts, like monday.com) keeps the tab's settings in the same shape
 * as a dashboard Chart widget (`widget`: X axis, Y axis columns each with its own function,
 * label and color, empty values, sort...) plus the filter the tab opens with (`filter`: text,
 * people and this board's Quick and Advanced filters). Columns are referenced by key
 * (`type:label`), the way the widget engine merges columns. Charts saved before keep their
 * version 1 keys (`group_by_column_id`, `aggregate_fn`, `value_column_id`...) until someone
 * changes them, and `chart_type` always stays at the top level for the Home preview.
 */
class BoardChartConfigService
{
    public const VERSION = 2;

    /** monday's chart type gallery, "column" types draw horizontal bars, "_100" stacks to 100%. */
    public const CHART_TYPES = [
        'bar', 'stacked_bar', 'stacked_bar_100',
        'column', 'stacked_column', 'stacked_column_100',
        'line', 'line_smooth', 'line_stepped', 'stacked_line', 'stacked_line_100',
        'area', 'stacked_area', 'stacked_area_100',
        'pie', 'donut', 'bubble', 'funnel',
    ];

    /** Most benchmark lines one chart draws. */
    public const MAX_BENCHMARKS = 5;

    /** How a funnel paints its stages: status label colors, all green, or blue with a green last stage. */
    public const FUNNEL_COLOR_MODES = ['status', 'green', 'blue_green'];

    /** "Choose groups" entry that follows whichever group is first on the board. */
    public const TOP_GROUP = '__top__';

    /** Most labels a chart keeps a custom name, color or place for. */
    public const MAX_CATEGORIES = 200;

    public const AGGREGATES = ['count', 'sum', 'average', 'median', 'min', 'max'];

    /** Most Y axis series one chart draws. */
    public const MAX_SERIES = 6;

    /** The "Count items" entry of the Y axis columns. */
    public const COUNT_SERIES = '__count__';

    /** How big a chart's saved settings may get, in bytes of JSON. */
    private const MAX_SETTINGS_BYTES = 16000;

    public function __construct(
        private readonly DashboardBoardService $dashboard_boards,
    ) {}

    /**
     * The widget style settings of a version 2 config, or null for a chart saved before.
     *
     * @param  array<string, mixed>|null  $config
     * @return array<string, mixed>|null
     */
    public static function widgetSettings(?array $config): ?array
    {
        if ((int) ($config['version'] ?? 1) < self::VERSION || ! is_array($config['widget'] ?? null)) {
            return null;
        }

        return $config['widget'];
    }

    /**
     * The settings of the Chart widget a Chart tab starts with, like monday's chart view (a
     * widgets view holding one Chart widget). A tab saved before keeps its chart: version 2
     * settings carry over as they are, version 1 column ids become widget column keys.
     *
     * @return array<string, mixed>
     */
    public static function starterWidgetSettings(BoardView $view): array
    {
        $config = $view->chart_config ?? [];
        $defaults = ['chart_type' => 'bar', 'date_bucket' => 'month', 'show_labels' => true, 'show_empty_values' => false, 'sort_by' => 'default'];

        $widget = self::widgetSettings($config);
        if ($widget !== null) {
            return [...$defaults, ...$widget];
        }
        if ($config === [] || ! isset($config['group_by_column_id'])) {
            return [...$defaults, 'chart_type' => in_array($config['chart_type'] ?? null, self::CHART_TYPES, true) ? $config['chart_type'] : 'bar'];
        }

        $source = BoardView::query()
            ->where('board_id', $view->board_id)
            ->when(isset($config['source_view_id']), fn ($query) => $query->whereKey($config['source_view_id']), fn ($query) => $query->where('is_primary', true))
            ->first();
        $columns = $source?->columns ?? collect();
        $keyOf = function ($column_id) use ($columns): ?string {
            if ($column_id === null || $column_id === '') {
                return null;
            }
            if ($column_id === '__group__') {
                return '__group__';
            }
            $column = $columns->first(fn (BoardColumn $entry) => (string) $entry->id === (string) $column_id);

            return $column !== null ? self::columnKey($column) : null;
        };

        $aggregate = in_array($config['aggregate_fn'] ?? null, ['count', 'sum', 'average'], true) ? $config['aggregate_fn'] : 'count';
        $value_column = $keyOf($config['value_column_id'] ?? null);
        $series = $aggregate === 'count' || $value_column === null
            ? ['column' => self::COUNT_SERIES, 'aggregate' => 'count']
            : ['column' => $value_column, 'aggregate' => $aggregate];

        return [
            ...$defaults,
            'chart_type' => in_array($config['chart_type'] ?? null, self::CHART_TYPES, true) ? $config['chart_type'] : 'bar',
            'x_axis' => $keyOf($config['group_by_column_id'] ?? null),
            'split_by' => $keyOf($config['split_by_column_id'] ?? null),
            'date_bucket' => in_array($config['date_bucket'] ?? null, ['day', 'week', 'month'], true) ? $config['date_bucket'] : 'month',
            'aggregate' => $series['aggregate'],
            'value_column' => $value_column,
            'y_columns' => [$series],
        ];
    }

    /**
     * The saved filter as the page reads it, with defaults for one never saved.
     *
     * @return array{search_query: string, person_ids: array<int, string>, board_filters: object}
     */
    public function presentFilter(BoardView $view): array
    {
        $filter = $view->chart_config['filter'] ?? [];

        return $this->dashboard_boards->presentSettings(is_array($filter) ? $filter : []);
    }

    /**
     * Saves the tab's settings and filter as a version 2 config. Version 1 keys stay as they
     * were, so nothing reading them breaks.
     *
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>|null  $filter
     * @return array<string, mixed>
     */
    public function save(WorkspaceNavigationItem $board, BoardView $view, array $settings, ?array $filter): array
    {
        if (strlen((string) json_encode($settings)) > self::MAX_SETTINGS_BYTES) {
            throw ValidationException::withMessages(['settings' => ['These chart settings are too large.']]);
        }

        $current = $view->chart_config ?? [];
        $settings['y_columns'] = array_values(array_slice($settings['y_columns'] ?? [], 0, self::MAX_SERIES));
        $chart_type = in_array($settings['chart_type'] ?? null, self::CHART_TYPES, true) ? $settings['chart_type'] : ($current['chart_type'] ?? 'bar');

        $config = [
            ...$current,
            'version' => self::VERSION,
            'chart_type' => $chart_type,
            'widget' => $settings,
            'filter' => $filter !== null
                ? $this->dashboard_boards->normalizeSettings($filter, [(string) $board->id])
                : ($current['filter'] ?? ['search_query' => '', 'person_ids' => [], 'board_filters' => []]),
        ];

        $view->update(['chart_config' => $config]);

        return $config;
    }

    /**
     * Items of the groups picked in "Choose groups" (`board_id:group_id` or `board_id:__top__`).
     * No pick means every group.
     *
     * @param  Collection<int, BoardItem>  $items
     * @param  array<int, mixed>|null  $group_ids
     * @param  int|null  $top_group_id  the board's first group right now
     * @return Collection<int, BoardItem>
     */
    public static function filterGroups(Collection $items, ?array $group_ids, int $board_id, ?int $top_group_id): Collection
    {
        if ($group_ids === null || $group_ids === []) {
            return $items;
        }

        $picked = [];
        foreach ($group_ids as $key) {
            [$key_board_id, $group_id] = array_pad(explode(':', (string) $key, 2), 2, '');
            if ((int) $key_board_id !== $board_id) {
                continue;
            }
            if ($group_id === self::TOP_GROUP) {
                if ($top_group_id !== null) {
                    $picked[$top_group_id] = true;
                }

                continue;
            }
            $picked[(int) $group_id] = true;
        }

        return $items->filter(fn (BoardItem $item) => isset($picked[(int) $item->group_id]))->values();
    }

    /**
     * The column a widget column key (`type:label`) points at, or null.
     *
     * @param  Collection<int|string, BoardColumn>  $columns
     */
    public static function columnForKey(Collection $columns, ?string $key, ?array $types = null): ?BoardColumn
    {
        if ($key === null || $key === '') {
            return null;
        }

        return $columns->first(fn (BoardColumn $column) => self::columnKey($column) === $key
            && ($types === null || in_array($column->type, $types, true)));
    }

    /** The widget engine's column key, see `columnKey` in the frontend's `widgetData.ts`. */
    public static function columnKey(BoardColumn $column): string
    {
        return $column->type.':'.mb_strtolower(trim((string) $column->label));
    }

    /**
     * The Y axis series of version 2 settings, as `{aggregate_fn, value_column_id, label, color}`.
     * Columns that are gone are left out, an empty list falls back to counting items.
     *
     * @param  array<string, mixed>  $settings
     * @param  Collection<int|string, BoardColumn>  $columns
     * @return array<int, array{aggregate_fn: string, value_column_id: string|null, label: string|null, color: string|null}>
     */
    public static function measures(array $settings, Collection $columns): array
    {
        $entries = $settings['y_columns'] ?? [];
        if (! is_array($entries) || $entries === []) {
            $aggregate = in_array($settings['aggregate'] ?? null, self::AGGREGATES, true) ? $settings['aggregate'] : 'count';
            $entries = [['column' => $aggregate === 'count' ? self::COUNT_SERIES : ($settings['value_column'] ?? null), 'aggregate' => $aggregate]];
        }

        $measures = [];
        foreach (array_slice($entries, 0, self::MAX_SERIES) as $entry) {
            $aggregate = in_array($entry['aggregate'] ?? null, self::AGGREGATES, true) ? $entry['aggregate'] : 'count';
            $label = isset($entry['label']) && is_string($entry['label']) && trim($entry['label']) !== '' ? trim($entry['label']) : null;
            $color = isset($entry['color']) && is_string($entry['color']) ? $entry['color'] : null;

            if ($aggregate === 'count' || ($entry['column'] ?? null) === self::COUNT_SERIES) {
                $measures[] = ['aggregate_fn' => 'count', 'value_column_id' => null, 'label' => $label, 'color' => $color];

                continue;
            }

            $column = self::columnForKey($columns, $entry['column'] ?? null, [BoardColumn::TYPE_NUMBER, BoardColumn::TYPE_RATING]);
            if ($column !== null) {
                $measures[] = ['aggregate_fn' => $aggregate, 'value_column_id' => (string) $column->id, 'label' => $label, 'color' => $color];
            }
        }

        return $measures !== [] ? $measures : [['aggregate_fn' => 'count', 'value_column_id' => null, 'label' => null, 'color' => null]];
    }

    /**
     * Items that pass the tab's saved filter: item name text, people on any People column and
     * this board's Quick and Advanced filters ("Due is This week"...). Runs before anything is
     * added up, so a total never includes an item the filter hides.
     *
     * @param  Collection<int, BoardItem>  $items
     * @param  Collection<int|string, BoardColumn>  $columns
     * @param  array<string, mixed>  $filter
     * @return Collection<int, BoardItem>
     */
    public static function filterItems(Collection $items, Collection $columns, array $filter, int $board_id, ?int $current_user_id): Collection
    {
        $query = mb_strtolower(trim((string) ($filter['search_query'] ?? '')));
        $person_ids = array_map('strval', (array) ($filter['person_ids'] ?? []));
        $board_filter = (array) (($filter['board_filters'] ?? [])[(string) $board_id] ?? []);

        $people_column_ids = $columns->filter(fn (BoardColumn $column) => $column->type === BoardColumn::TYPE_PEOPLE)->map(fn (BoardColumn $column) => $column->id)->values();
        $filter_state = [
            'quick_filter_selections' => (array) ($board_filter['quick_filter_selections'] ?? []),
            'advanced_filter_rows' => array_values((array) ($board_filter['advanced_filter_rows'] ?? [])),
            'advanced_filter_operator' => ($board_filter['advanced_filter_operator'] ?? 'and') === 'or' ? 'or' : 'and',
        ];
        $evaluator = BoardItemFilterEvaluator::hasActiveFilters($filter_state)
            ? new BoardItemFilterEvaluator(
                $columns->keyBy(fn (BoardColumn $column) => (string) $column->id),
                $current_user_id,
                Carbon::today()->toDateString(),
            )
            : null;

        return $items->filter(function (BoardItem $item) use ($query, $person_ids, $people_column_ids, $evaluator, $filter_state) {
            if ($query !== '' && ! str_contains(mb_strtolower((string) $item->name), $query)) {
                return false;
            }
            if ($person_ids !== []) {
                $assigned = $item->values
                    ->filter(fn ($value) => $people_column_ids->contains($value->column_id) && is_array($value->value))
                    ->flatMap(fn ($value) => array_map('strval', $value->value))
                    ->all();
                if (array_intersect($assigned, $person_ids) === []) {
                    return false;
                }
            }

            return $evaluator === null || $evaluator->matches($item, $filter_state);
        })->values();
    }
}
