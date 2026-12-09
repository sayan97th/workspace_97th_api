<?php

namespace App\Services\Dashboard;

use App\Models\BoardColumn;
use App\Models\BoardView;
use App\Models\DashboardBoard;
use App\Models\User;
use App\Models\WorkspaceNavigationItem;
use App\Services\Board\BoardDataFingerprint;
use App\Services\Board\BoardViewResolver;
use App\Services\Board\ColumnPermissionService;
use App\Support\VisibleBoards;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The data every widget of a dashboard reads, in one request: for each connected board the
 * viewer can open, the Main table's columns, tables (groups) and items with only the values
 * widgets use (status, dates, timelines, numbers, people, files...).
 *
 * Widgets aggregate this on the device (charts, numbers, battery, calendar...), so changing a
 * widget's settings or the dashboard filter redraws at once, without another round trip.
 * Columns the viewer may not see (column permissions) and private boards they were not added
 * to are never part of it.
 *
 * Built for big boards (30,000+ items): rows are read with the query builder (no Eloquent
 * models, so soft deleted items are left out by hand), values are fetched one chunk of items
 * at a time, and the JSON is streamed out as it is built, so memory stays flat whatever the
 * board size. Every payload carries a
 * `version` (a fingerprint of the boards' items, values, columns and tables): a client that
 * sends it back gets `{not_modified: true}` when nothing changed, instead of the whole payload.
 */
class DashboardDataService
{
    /** Default for `dashboard.widget_data.max_items`, items one payload sends across all its boards. */
    public const MAX_ITEMS = 50000;

    /** Default for `dashboard.widget_data.max_subitems`, subitems one board sends. */
    public const MAX_SUBITEMS = 50000;

    /** Default for `dashboard.widget_data.chunk_size`, items read per query while streaming. */
    public const CHUNK_SIZE = 1000;

    /** Bumped whenever the payload's shape changes, so a client never keeps a stale shape. */
    private const PAYLOAD_SCHEMA = 2;

    /** Output is sent to the client in pieces of about this many bytes. */
    private const FLUSH_BYTES = 65536;

    private const JSON_OPTIONS = JsonResponse::DEFAULT_ENCODING_OPTIONS | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE;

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

    /** Output waiting to be sent, see {@see write()}. */
    private string $buffer = '';

    /** @var array<int, true> Everyone assigned on the items sent so far, keyed by user id. */
    private array $person_ids = [];

    /** Whether the app stores timestamps in UTC, see {@see isoDate()}. */
    private ?bool $is_utc = null;

    public function __construct(
        private readonly BoardViewResolver $view_resolver,
        private readonly ColumnPermissionService $column_permissions,
        private readonly BoardDataFingerprint $fingerprints,
    ) {}

    /** How many items one payload sends across all its boards. */
    public static function maxItems(): int
    {
        return max(1, (int) config('dashboard.widget_data.max_items', self::MAX_ITEMS));
    }

    /** How many subitems one board sends. */
    public static function maxSubitems(): int
    {
        return max(0, (int) config('dashboard.widget_data.max_subitems', self::MAX_SUBITEMS));
    }

    /** @return int<50, max> */
    private static function chunkSize(): int
    {
        return max(50, (int) config('dashboard.widget_data.chunk_size', self::CHUNK_SIZE));
    }

    /**
     * The connected boards of a dashboard the viewer may open, in the dashboard's order.
     *
     * @return Collection<int, WorkspaceNavigationItem>
     */
    public function visibleBoards(WorkspaceNavigationItem $dashboard, User $user): Collection
    {
        return $dashboard->dashboardBoards()->with('board')->get()
            ->map(fn (DashboardBoard $link) => $link->board)
            ->filter(fn (?WorkspaceNavigationItem $board) => $board !== null && ! $board->is_archived && VisibleBoards::canView($user, $board))
            ->values();
    }

    /**
     * The widget data response for a list of boards. Callers have already checked the viewer
     * may open every board in the list (a board's Dashboard or Chart tab reads only its own).
     *
     * `known_version` is the `version` of the payload the client already holds: when nothing
     * changed since, a tiny `{not_modified: true, version}` answers instead of the payload.
     *
     * @param  Collection<int, WorkspaceNavigationItem>  $source_boards
     */
    public function respond(Collection $source_boards, User $user, ?string $known_version = null): Response
    {
        $plans = $this->plan($source_boards, $user);
        $version = $this->version($plans);

        if ($known_version !== null && hash_equals($version, $known_version)) {
            return response()->json(['not_modified' => true, 'version' => $version]);
        }

        return new StreamedResponse(fn () => $this->stream($plans, $version), 200, [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * The whole payload as an array, for callers that need it in memory (small boards only).
     *
     * @param  Collection<int, WorkspaceNavigationItem>  $source_boards
     * @return array<string, mixed>
     */
    public function buildForBoards(Collection $source_boards, User $user): array
    {
        $plans = $this->plan($source_boards, $user);

        ob_start();
        try {
            $this->stream($plans, $this->version($plans));
        } finally {
            $json = (string) ob_get_clean();
        }

        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    // ── Planning ─────────────────────────────────────────────────────────────

    /**
     * What each board sends, decided before a byte goes out: its Main table, columns, tables
     * and how many items fit under the limit. Only cheap queries run here, the items are read
     * while streaming.
     *
     * @param  Collection<int, WorkspaceNavigationItem>  $source_boards
     * @return array{boards: array<int, array<string, mixed>>, is_truncated: bool, max_items: int}
     */
    private function plan(Collection $source_boards, User $user): array
    {
        $remaining = self::maxItems();
        $is_truncated = false;
        $boards = [];

        foreach ($source_boards as $board) {
            $plan = [
                'board' => $board,
                'view' => null,
                'columns' => collect(),
                'subitem_columns' => collect(),
                'groups' => collect(),
                'item_limit' => 0,
                'hidden_ids' => [],
            ];

            $view = $this->view_resolver->resolveForRead($board, null);
            if ($view !== null) {
                $hidden_ids = $this->column_permissions->hiddenColumnIds($board->id, $user);
                $groups = $view->groups()->where('is_archived', false)->orderBy('id')
                    ->get(['id', 'board_view_id', 'name', 'accent_color', 'position']);

                $item_count = $groups->isEmpty() ? 0 : DB::table('board_items')
                    ->whereIn('group_id', $groups->pluck('id'))
                    ->whereNull('parent_id')
                    ->whereNull('deleted_at')
                    ->where('is_archived', false)
                    ->count();

                if ($item_count > $remaining) {
                    $is_truncated = true;
                }
                $item_limit = min($item_count, max(0, $remaining));
                $remaining -= $item_limit;

                $plan = [
                    ...$plan,
                    'view' => $view,
                    'columns' => $this->dataColumns($view, BoardColumn::SCOPE_ITEM, $hidden_ids),
                    'subitem_columns' => $this->dataColumns($view, BoardColumn::SCOPE_SUBITEM, $hidden_ids),
                    'groups' => $groups,
                    'item_limit' => $item_limit,
                    'hidden_ids' => $hidden_ids,
                ];
            }

            $boards[] = $plan;
        }

        return ['boards' => $boards, 'is_truncated' => $is_truncated, 'max_items' => self::maxItems()];
    }

    /**
     * A fingerprint of everything the payload holds: each board's items, values, columns and
     * tables ({@see BoardDataFingerprint}), what the viewer may see of them and the limits.
     * Equal versions mean an equal payload.
     *
     * @param  array{boards: array<int, array<string, mixed>>, is_truncated: bool, max_items: int}  $plans
     */
    private function version(array $plans): string
    {
        $parts = [self::PAYLOAD_SCHEMA, $plans['max_items'], self::maxSubitems()];

        foreach ($plans['boards'] as $plan) {
            /** @var WorkspaceNavigationItem $board */
            $board = $plan['board'];
            $board_id = $board->id;
            $parts[] = [$board_id, $board->label, $plan['view']?->id, $plan['item_limit'], $plan['hidden_ids']];

            if ($plan['view'] !== null) {
                $parts[] = $this->fingerprints->forBoard($board_id);
            }
        }

        return BoardDataFingerprint::hash($parts);
    }

    // ── Streaming ────────────────────────────────────────────────────────────

    /**
     * Writes the payload, one board and one chunk of items at a time:
     * `{version, is_truncated, max_items, boards: [...], people: [...]}`.
     *
     * @param  array{boards: array<int, array<string, mixed>>, is_truncated: bool, max_items: int}  $plans
     */
    private function stream(array $plans, string $version): void
    {
        $this->buffer = '';
        $this->person_ids = [];

        try {
            $this->write('{"version":'.$this->encode($version)
                .',"is_truncated":'.$this->encode($plans['is_truncated'])
                .',"max_items":'.$this->encode($plans['max_items'])
                .',"boards":[');

            foreach ($plans['boards'] as $index => $plan) {
                if ($index > 0) {
                    $this->write(',');
                }
                $this->streamBoard($plan);
            }

            $this->write('],"people":'.$this->encode($this->people(array_keys($this->person_ids))).'}');
        } catch (Throwable $error) {
            // Headers are already out: the client reads a broken payload as a failed load and retries.
            report($error);
        } finally {
            $this->flush(true);
            $this->person_ids = [];
        }
    }

    /**
     * One board: `{id, label, columns, groups, subitem_columns, items: [...], subitems: [...]}`.
     *
     * @param  array<string, mixed>  $plan
     */
    private function streamBoard(array $plan): void
    {
        /** @var WorkspaceNavigationItem $board */
        $board = $plan['board'];
        /** @var Collection<int, BoardColumn> $columns */
        $columns = $plan['columns'];
        /** @var Collection<int, BoardColumn> $subitem_columns */
        $subitem_columns = $plan['subitem_columns'];

        $this->write('{"id":'.$this->encode($board->id)
            .',"label":'.$this->encode($board->label)
            .',"columns":'.$this->encode($this->columnPayload($columns))
            .',"groups":'.$this->encode($plan['groups']->map(fn ($group) => [
                'id' => $group->id,
                'name' => $group->name,
                'color' => $group->accent_color,
            ])->values()->all())
            .',"subitem_columns":'.$this->encode($this->columnPayload($subitem_columns))
            .',"items":[');

        $group_by_item = $this->streamItems($plan['groups'], $columns, (int) $plan['item_limit']);

        $this->write('],"subitems":[');
        $this->streamSubitems($group_by_item, $subitem_columns);
        $this->write(']}');
    }

    /**
     * The board's items in board order (table position, then row position), each with its
     * widget values. Returns item id to group id, for the subitems.
     *
     * @param  Collection<int, mixed>  $groups
     * @param  Collection<int, BoardColumn>  $columns
     * @return array<int, int>
     */
    private function streamItems(Collection $groups, Collection $columns, int $limit): array
    {
        if ($limit <= 0 || $groups->isEmpty()) {
            return [];
        }

        // Only ids, names and tables here: about 100 bytes a row even on 50,000 items.
        $rows = DB::table('board_items')
            ->join('board_groups', 'board_groups.id', '=', 'board_items.group_id')
            ->whereIn('board_items.group_id', $groups->pluck('id'))
            ->whereNull('board_items.parent_id')
            ->whereNull('board_items.deleted_at')
            ->where('board_items.is_archived', false)
            ->orderBy('board_groups.position')
            ->orderBy('board_groups.id')
            ->orderBy('board_items.position')
            ->orderBy('board_items.id')
            ->limit($limit)
            ->get(['board_items.id', 'board_items.group_id', 'board_items.name', 'board_items.created_at']);

        $types_by_id = $this->typesById($columns);
        $people_ids = $this->peopleColumnIds($columns);
        $group_by_item = [];
        $is_first = true;

        foreach ($rows->chunk(self::chunkSize()) as $chunk) {
            $values_by_item = $this->valuesFor($chunk->pluck('id')->all(), $types_by_id);

            foreach ($chunk as $row) {
                $values = $values_by_item[$row->id] ?? [];
                $this->collectPeople($values, $people_ids);
                $group_by_item[(int) $row->id] = (int) $row->group_id;

                $this->write(($is_first ? '' : ',').$this->encode([
                    'id' => (int) $row->id,
                    'name' => (string) $row->name,
                    'group_id' => (int) $row->group_id,
                    'created_at' => $this->isoDate($row->created_at),
                    // An item without values must still be a JSON object, not an empty array.
                    'values' => (object) $values,
                ]));
                $is_first = false;
            }
        }

        return $group_by_item;
    }

    /**
     * Subitems of the items sent, for a chart on a "Subitems of" X-axis. Each one carries its
     * parent's group, so "Groups" and the filters (which run on the parents) narrow them too.
     * Boards without subitem columns send none.
     *
     * @param  array<int, int>  $group_by_parent
     * @param  Collection<int, BoardColumn>  $columns
     */
    private function streamSubitems(array $group_by_parent, Collection $columns): void
    {
        $remaining = self::maxSubitems();
        if ($group_by_parent === [] || $columns->isEmpty() || $remaining <= 0) {
            return;
        }

        $types_by_id = $this->typesById($columns);
        $people_ids = $this->peopleColumnIds($columns);
        $is_first = true;

        foreach (array_chunk(array_keys($group_by_parent), self::chunkSize()) as $parent_ids) {
            $rows = DB::table('board_items')
                ->whereIn('parent_id', $parent_ids)
                ->whereNull('deleted_at')
                ->where('is_archived', false)
                ->orderBy('parent_id')
                ->orderBy('position')
                ->orderBy('id')
                ->limit($remaining)
                ->get(['id', 'parent_id', 'name', 'created_at']);

            if ($rows->isEmpty()) {
                continue;
            }

            $values_by_item = $this->valuesFor($rows->pluck('id')->all(), $types_by_id);

            foreach ($rows as $row) {
                $values = $values_by_item[$row->id] ?? [];
                $this->collectPeople($values, $people_ids);

                $this->write(($is_first ? '' : ',').$this->encode([
                    'id' => (int) $row->id,
                    'name' => (string) $row->name,
                    'parent_id' => (int) $row->parent_id,
                    'group_id' => $group_by_parent[(int) $row->parent_id] ?? 0,
                    'created_at' => $this->isoDate($row->created_at),
                    'values' => (object) $values,
                ]));
                $is_first = false;
            }

            $remaining -= $rows->count();
            if ($remaining <= 0) {
                return;
            }
        }
    }

    /**
     * Widget values of a chunk of items, keyed by item id then column id. Empty values are
     * left out, like a cell nobody filled.
     *
     * @param  array<int, int>  $item_ids
     * @param  array<int, string>  $types_by_id
     * @return array<int, array<int, mixed>>
     */
    private function valuesFor(array $item_ids, array $types_by_id): array
    {
        if ($item_ids === [] || $types_by_id === []) {
            return [];
        }

        $values_by_item = [];
        $rows = DB::table('board_item_values')
            ->whereIn('item_id', $item_ids)
            ->whereIn('column_id', array_keys($types_by_id))
            ->get(['item_id', 'column_id', 'value']);

        foreach ($rows as $row) {
            $value = $row->value === null ? null : json_decode((string) $row->value, true);
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            // Int keys in PHP, `(object)` turns them into the JSON object's text keys.
            $column_id = (int) $row->column_id;
            $values_by_item[(int) $row->item_id][$column_id] = $this->widgetValue($types_by_id[$column_id] ?? null, $value);
        }

        return $values_by_item;
    }

    // ── Columns and values ───────────────────────────────────────────────────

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
     * Column id to column type.
     *
     * @param  Collection<int, BoardColumn>  $columns
     * @return array<int, string>
     */
    private function typesById(Collection $columns): array
    {
        return $columns->mapWithKeys(fn (BoardColumn $column) => [(int) $column->id => $column->type])->all();
    }

    /**
     * @param  Collection<int, BoardColumn>  $columns
     * @return array<int, int>
     */
    private function peopleColumnIds(Collection $columns): array
    {
        return $columns->where('type', BoardColumn::TYPE_PEOPLE)->map(fn (BoardColumn $column) => (int) $column->id)->values()->all();
    }

    /**
     * @param  array<int, mixed>  $values
     * @param  array<int, int>  $people_column_ids
     */
    private function collectPeople(array $values, array $people_column_ids): void
    {
        foreach ($people_column_ids as $column_id) {
            foreach ((array) ($values[$column_id] ?? []) as $person_id) {
                $this->person_ids[(int) $person_id] = true;
            }
        }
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

    /** A stored timestamp as ISO 8601, the same text Eloquent's `toIso8601String()` gives. */
    private function isoDate(?string $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        // Stored as `Y-m-d H:i:s` in UTC: formatted as text, 30,000 Carbon objects cost more than the query.
        if ($this->is_utc ??= config('app.timezone') === 'UTC') {
            if (strlen($raw) === 19 && $raw[10] === ' ') {
                return substr($raw, 0, 10).'T'.substr($raw, 11).'+00:00';
            }
        }

        return Carbon::parse($raw)->toIso8601String();
    }

    /**
     * Names and photos of everyone assigned on these boards, for charts split by person and the calendar.
     *
     * @param  array<int, int>  $person_ids
     * @return array<int, array<string, mixed>>
     */
    private function people(array $person_ids): array
    {
        $ids = array_values(array_filter($person_ids));
        if ($ids === []) {
            return [];
        }

        return collect(array_chunk($ids, self::chunkSize()))
            ->flatMap(fn (array $chunk) => User::query()->whereIn('id', $chunk)->get())
            ->map(fn (User $person) => [
                'id' => (string) $person->id,
                'full_name' => $person->full_name,
                'profile_photo_url' => $person->profile_photo_url,
            ])
            ->values()
            ->all();
    }

    // ── Output ───────────────────────────────────────────────────────────────

    private function encode(mixed $value): string
    {
        return json_encode($value, self::JSON_OPTIONS | JSON_THROW_ON_ERROR);
    }

    private function write(string $json): void
    {
        $this->buffer .= $json;
        $this->flush(false);
    }

    private function flush(bool $is_final): void
    {
        if ($this->buffer === '' || (! $is_final && strlen($this->buffer) < self::FLUSH_BYTES)) {
            return;
        }

        echo $this->buffer;
        $this->buffer = '';
        flush();
    }
}
