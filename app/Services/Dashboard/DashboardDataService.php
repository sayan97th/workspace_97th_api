<?php

namespace App\Services\Dashboard;

use App\Models\BoardColumn;
use App\Models\BoardItem;
use App\Models\BoardItemValue;
use App\Models\BoardView;
use App\Models\DashboardBoard;
use App\Models\User;
use App\Models\WorkspaceNavigationItem;
use App\Services\Board\BoardViewResolver;
use App\Services\Board\ColumnPermissionService;
use App\Support\VisibleBoards;
use Illuminate\Support\Collection;

/**
 * The data every widget of a dashboard reads, in one request: for each connected board the
 * viewer can open, the Main table's columns, tables (groups) and items with only the values
 * widgets use (status, dates, timelines, numbers, people, files...).
 *
 * Widgets aggregate this on the device (charts, numbers, battery, calendar...), so changing a
 * widget's settings or the dashboard filter redraws at once, without another round trip.
 * Columns the viewer may not see (column permissions) and private boards they were not added
 * to are never part of it.
 */
class DashboardDataService
{
    /** How many items one dashboard reads across all its boards, the rest is left out (`is_truncated`). */
    public const MAX_ITEMS = 5000;

    /** How many subitems one board sends, for charts on a "Subitems of" X-axis. */
    public const MAX_SUBITEMS = 5000;

    /** The column types widgets read, every other column's values stay on the board. */
    public const DATA_COLUMN_TYPES = [
        BoardColumn::TYPE_STATUS,
        BoardColumn::TYPE_LABEL,
        BoardColumn::TYPE_DROPDOWN,
        BoardColumn::TYPE_PEOPLE,
        BoardColumn::TYPE_DATE,
        BoardColumn::TYPE_TIMELINE,
        BoardColumn::TYPE_NUMBER,
        BoardColumn::TYPE_FILES,
        BoardColumn::TYPE_CHECKBOX,
        BoardColumn::TYPE_RATING,
        BoardColumn::TYPE_TEXT,
        // For the table under a chart ("Choose which columns to show") and Vote on the Y-axis.
        BoardColumn::TYPE_VOTE,
        BoardColumn::TYPE_LONG_TEXT,
        BoardColumn::TYPE_EMAIL,
        BoardColumn::TYPE_PHONE,
        BoardColumn::TYPE_LINK,
    ];

    /** File fields a Files Gallery needs, everything else (storage paths) stays on the server. */
    private const FILE_FIELDS = ['id', 'kind', 'source', 'file_name', 'url', 'mime_type', 'size_bytes', 'thumb_url', 'width', 'height'];

    public function __construct(
        private readonly BoardViewResolver $view_resolver,
        private readonly ColumnPermissionService $column_permissions,
    ) {}

    /**
     * @return array{boards: array<int, array<string, mixed>>, people: array<int, array<string, mixed>>, is_truncated: bool, max_items: int}
     */
    public function build(WorkspaceNavigationItem $dashboard, User $user): array
    {
        $boards = $dashboard->dashboardBoards()->with('board')->get()
            ->map(fn (DashboardBoard $link) => $link->board)
            ->filter(fn (?WorkspaceNavigationItem $board) => $board !== null && ! $board->is_archived && VisibleBoards::canView($user, $board))
            ->values();

        return $this->buildForBoards($boards, $user);
    }

    /**
     * The same payload for a given list of boards: a board's Dashboard tab reads only its own
     * board. Callers have already checked the viewer may open every board in the list.
     *
     * @param  Collection<int, WorkspaceNavigationItem>  $source_boards
     * @return array{boards: array<int, array<string, mixed>>, people: array<int, array<string, mixed>>, is_truncated: bool, max_items: int}
     */
    public function buildForBoards(Collection $source_boards, User $user): array
    {
        $remaining = self::MAX_ITEMS;
        $is_truncated = false;
        $boards = [];
        $person_ids = collect();

        foreach ($source_boards as $board) {
            $payload = $this->boardData($board, $user, $remaining, $is_truncated);
            $remaining -= count($payload['items']);

            $people_column_ids = collect($payload['columns'])->where('type', BoardColumn::TYPE_PEOPLE)->pluck('id')->all();
            foreach ($payload['items'] as $entry) {
                foreach ($people_column_ids as $column_id) {
                    $person_ids = $person_ids->merge((array) ($entry['values'][$column_id] ?? []));
                }
            }
            $subitem_people_ids = collect($payload['subitem_columns'])->where('type', BoardColumn::TYPE_PEOPLE)->pluck('id')->all();
            foreach ($payload['subitems'] as $entry) {
                foreach ($subitem_people_ids as $column_id) {
                    $person_ids = $person_ids->merge((array) ($entry['values']->{$column_id} ?? []));
                }
            }

            // An item without values must still be a JSON object, not an empty array.
            $payload['items'] = array_map(fn (array $entry) => [...$entry, 'values' => (object) $entry['values']], $payload['items']);
            $boards[] = $payload;
        }

        return [
            'boards' => $boards,
            'people' => $this->people($person_ids),
            'is_truncated' => $is_truncated,
            'max_items' => self::MAX_ITEMS,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function boardData(WorkspaceNavigationItem $board, User $user, int $remaining, bool &$is_truncated): array
    {
        $base = [
            'id' => $board->id,
            'label' => $board->label,
            'columns' => [],
            'groups' => [],
            'items' => [],
            'subitem_columns' => [],
            'subitems' => [],
        ];

        $view = $this->view_resolver->resolveForRead($board, null);
        if ($view === null) {
            return $base;
        }

        $hidden_ids = $this->column_permissions->hiddenColumnIds($board->id, $user);

        $columns = $this->dataColumns($view, BoardColumn::SCOPE_ITEM, $hidden_ids);
        $subitem_columns = $this->dataColumns($view, BoardColumn::SCOPE_SUBITEM, $hidden_ids);

        $groups = $view->groups()->where('is_archived', false)->get(['id', 'board_view_id', 'name', 'accent_color', 'position']);
        $group_position = $groups->pluck('position', 'id');
        $column_ids = $columns->pluck('id')->all();

        $items = collect();
        if ($remaining > 0 && $groups->isNotEmpty()) {
            $items = BoardItem::query()
                ->whereIn('group_id', $groups->pluck('id'))
                ->whereNull('parent_id')
                ->where('is_archived', false)
                ->orderBy('position')
                ->limit($remaining + 1)
                ->with(['values' => fn ($query) => $query->whereIn('column_id', $column_ids === [] ? [0] : $column_ids)])
                ->get(['id', 'board_id', 'group_id', 'name', 'position', 'created_at']);

            if ($items->count() > $remaining) {
                $is_truncated = true;
                $items = $items->take($remaining);
            }

            $items = $items->sortBy(fn (BoardItem $item) => [$group_position[$item->group_id] ?? 0, $item->position])->values();
        } elseif ($remaining <= 0) {
            $is_truncated = true;
        }

        $types_by_id = $columns->pluck('type', 'id');

        return [
            ...$base,
            'columns' => $this->columnPayload($columns),
            'groups' => $groups->map(fn ($group) => [
                'id' => $group->id,
                'name' => $group->name,
                'color' => $group->accent_color,
            ])->values()->all(),
            'items' => $items->map(fn (BoardItem $item) => [
                'id' => $item->id,
                'name' => $item->name,
                'group_id' => $item->group_id,
                'created_at' => $item->created_at?->toIso8601String(),
                'values' => $this->itemValues($item, $types_by_id),
            ])->all(),
            'subitem_columns' => $this->columnPayload($subitem_columns),
            'subitems' => $this->subitems($items, $subitem_columns),
        ];
    }

    /**
     * The columns widgets read on one level of the board: the items' own or the subitems'.
     *
     * @param  array<int, int>  $hidden_ids
     * @return Collection<int, BoardColumn>
     */
    private function dataColumns(BoardView $view, string $scope, array $hidden_ids): Collection
    {
        return $view->columns()
            ->where('scope', $scope)
            ->whereIn('type', self::DATA_COLUMN_TYPES)
            ->when($hidden_ids !== [], fn ($query) => $query->whereNotIn('id', $hidden_ids))
            ->get(['id', 'board_id', 'board_view_id', 'label', 'type', 'config', 'position']);
    }

    /**
     * @param  Collection<int, BoardColumn>  $columns
     * @return array<int, array<string, mixed>>
     */
    private function columnPayload(Collection $columns): array
    {
        return $columns->map(fn (BoardColumn $column) => [
            'id' => (string) $column->id,
            'label' => $column->label,
            'type' => $column->type,
            'options' => collect($column->config['options'] ?? [])
                ->map(fn ($option) => [
                    'id' => (string) ($option['id'] ?? ''),
                    'label' => (string) ($option['label'] ?? ''),
                    'color' => (string) ($option['color'] ?? '#c4c4c4'),
                ])
                ->values()
                ->all(),
        ])->values()->all();
    }

    /**
     * @param  Collection<int|string, string>  $types_by_id
     * @return array<string, mixed>
     */
    private function itemValues(BoardItem $item, Collection $types_by_id): array
    {
        return $item->values
            ->filter(fn (BoardItemValue $value) => $value->value !== null && $value->value !== '' && $value->value !== [])
            ->mapWithKeys(fn (BoardItemValue $value) => [
                (string) $value->column_id => $this->widgetValue($types_by_id[$value->column_id] ?? null, $value->value),
            ])
            ->all();
    }

    /**
     * Subitems of the items sent, for a chart on a "Subitems of" X-axis. Each one carries its
     * parent's group, so "Groups" and the filters (which run on the parents) narrow them too.
     * Boards without subitem columns send none.
     *
     * @param  Collection<int, BoardItem>  $items
     * @param  Collection<int, BoardColumn>  $columns
     * @return array<int, array<string, mixed>>
     */
    private function subitems(Collection $items, Collection $columns): array
    {
        if ($items->isEmpty() || $columns->isEmpty()) {
            return [];
        }

        $group_by_parent = $items->pluck('group_id', 'id');
        $column_ids = $columns->pluck('id')->all();
        $types_by_id = $columns->pluck('type', 'id');

        return BoardItem::query()
            ->whereIn('parent_id', $group_by_parent->keys())
            ->where('is_archived', false)
            ->orderBy('parent_id')
            ->orderBy('position')
            ->limit(self::MAX_SUBITEMS)
            ->with(['values' => fn ($query) => $query->whereIn('column_id', $column_ids)])
            ->get(['id', 'parent_id', 'name', 'position', 'created_at'])
            ->map(fn (BoardItem $subitem) => [
                'id' => $subitem->id,
                'name' => $subitem->name,
                'parent_id' => $subitem->parent_id,
                'group_id' => $group_by_parent[$subitem->parent_id] ?? 0,
                'created_at' => $subitem->created_at?->toIso8601String(),
                'values' => (object) $this->itemValues($subitem, $types_by_id),
            ])
            ->all();
    }

    /**
     * A value trimmed to what widgets need: files lose their storage paths, people become strings.
     */
    private function widgetValue(?string $type, mixed $value): mixed
    {
        return match ($type) {
            BoardColumn::TYPE_FILES => collect(is_array($value) ? $value : [])
                ->filter(fn ($file) => is_array($file) && isset($file['url']))
                ->map(fn (array $file) => array_intersect_key($file, array_flip(self::FILE_FIELDS)))
                ->values()
                ->all(),
            BoardColumn::TYPE_PEOPLE, BoardColumn::TYPE_DROPDOWN, BoardColumn::TYPE_VOTE => array_values(array_map('strval', (array) $value)),
            // Widgets only show a line of a long text, never the whole note.
            BoardColumn::TYPE_LONG_TEXT => is_string($value) ? mb_substr(trim(strip_tags($value)), 0, 200) : $value,
            default => $value,
        };
    }

    /**
     * Names and photos of everyone assigned on these boards, for charts split by person and the calendar.
     *
     * @param  Collection<int, mixed>  $person_ids
     * @return array<int, array<string, mixed>>
     */
    private function people(Collection $person_ids): array
    {
        $ids = $person_ids->map(fn ($id) => (int) $id)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return User::query()
            ->whereIn('id', $ids)
            ->get()
            ->map(fn (User $person) => [
                'id' => (string) $person->id,
                'full_name' => $person->full_name,
                'profile_photo_url' => $person->profile_photo_url,
            ])
            ->values()
            ->all();
    }
}
