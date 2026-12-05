<?php

namespace App\Services\Dashboard;

use App\Http\Resources\BoardResource;
use App\Models\DashboardBoard;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use App\Support\VisibleBoards;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Connect boards" on a dashboard, like monday.com: a dashboard stacks the Main table of every
 * board it is connected to, so its viewers see their active work across boards in one place,
 * filtered together by text and by the people assigned to each item.
 *
 * A connection never copies anything, the board keeps its own data, permissions and privacy.
 * A private board connected by someone who can open it still shows up for everyone else as a
 * locked placeholder, never with its name or items.
 */
class DashboardBoardService
{
    /** How many boards one dashboard can show, monday.com caps a dashboard at 50 boards. */
    public const MAX_CONNECTED_BOARDS = 50;

    /** How many boards the "Connect boards" picker lists for one search. */
    public const MAX_BOARD_OPTIONS = 200;

    /** How many people the saved People filter may hold. */
    public const MAX_FILTER_PEOPLE = 100;

    /** How many Advanced filters rules one connected board's dashboard filter may hold. */
    public const MAX_FILTER_RULES = 30;

    /**
     * The dashboard's connected boards in stacking order, each one resolved for `$user`:
     * the full board payload (the same one `GET /api/boards/{id}` returns) when they can open
     * it, or a locked placeholder when it is a private board they were not added to.
     * Deleted and archived boards are left out, the same way the sidebar leaves them out.
     *
     * @return array<int, array<string, mixed>>
     */
    public function connectedBoards(WorkspaceNavigationItem $dashboard, User $user): array
    {
        $links = $dashboard->dashboardBoards()
            ->with(['board' => fn ($query) => $query->with(['creator', 'workspace.owners'])->withCount('comments')])
            ->get()
            ->filter(fn (DashboardBoard $link) => $link->board !== null && ! $link->board->is_archived && $link->board->workspace !== null);

        return $links->map(function (DashboardBoard $link) use ($user) {
            $board = $link->board;

            if (! VisibleBoards::canView($user, $board)) {
                return [
                    'id' => $board->id,
                    'position' => $link->position,
                    'is_accessible' => false,
                    'board' => null,
                    'workspace_badge' => null,
                ];
            }

            return [
                'id' => $board->id,
                'position' => $link->position,
                'is_accessible' => true,
                'board' => new BoardResource($board),
                'workspace_badge' => $this->workspaceBadge($board->workspace),
            ];
        })->values()->all();
    }

    /**
     * Replaces the dashboard's connected boards with `$board_ids`, in that order. Boards that
     * stay connected keep their row, so only what changed is written. Every new board must be
     * one `$user` can open and a real board (not a doc, a dashboard or this dashboard itself);
     * a private board somebody else connected and `$user` cannot see is kept as it was.
     *
     * @param  array<int, int>  $board_ids
     */
    public function sync(WorkspaceNavigationItem $dashboard, array $board_ids, User $user): void
    {
        $board_ids = array_values(array_unique(array_map('intval', $board_ids)));

        if (count($board_ids) > self::MAX_CONNECTED_BOARDS) {
            throw ValidationException::withMessages([
                'board_ids' => ['A dashboard can connect up to '.self::MAX_CONNECTED_BOARDS.' boards.'],
            ]);
        }

        $current_ids = $dashboard->dashboardBoards()->pluck('board_id')->map(fn ($id) => (int) $id)->all();
        $new_ids = array_values(array_diff($board_ids, $current_ids));

        if ($new_ids !== []) {
            $allowed_ids = $this->connectableBoardsQuery($user, $dashboard)
                ->whereIn('id', $new_ids)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $refused_ids = array_diff($new_ids, $allowed_ids);
            if ($refused_ids !== []) {
                throw ValidationException::withMessages([
                    'board_ids' => ['Some of these boards cannot be connected to this dashboard.'],
                ]);
            }
        }

        DB::transaction(function () use ($dashboard, $board_ids, $user) {
            $dashboard->dashboardBoards()->whereNotIn('board_id', $board_ids)->delete();

            foreach ($board_ids as $position => $board_id) {
                DashboardBoard::query()->updateOrCreate(
                    ['dashboard_id' => $dashboard->id, 'board_id' => $board_id],
                    ['position' => $position],
                );
            }

            // Rows created by this call record who connected the board.
            DashboardBoard::query()
                ->where('dashboard_id', $dashboard->id)
                ->whereNull('created_by_id')
                ->whereIn('board_id', $board_ids)
                ->update(['created_by_id' => $user->id]);
        });
    }

    /**
     * Every board `$user` could connect to `$dashboard`, for the "Connect boards" picker:
     * name, privacy and "Workspace > Folder" location, optionally narrowed by `$search`.
     *
     * @return array<int, array<string, mixed>>
     */
    public function boardOptions(WorkspaceNavigationItem $dashboard, User $user, string $search = ''): array
    {
        $search = trim($search);

        $boards = $this->connectableBoardsQuery($user, $dashboard)
            ->with(['workspace', 'parent.parent.parent'])
            ->when($search !== '', fn (Builder $query) => $query->where('label', 'like', '%'.addcslashes($search, '%_\\').'%'))
            ->orderBy('label')
            ->limit(self::MAX_BOARD_OPTIONS)
            ->get();

        return $boards->map(fn (WorkspaceNavigationItem $board) => [
            'id' => $board->id,
            'label' => $board->label,
            'board_type' => $board->board_type,
            'workspace' => [
                'id' => $board->workspace->id,
                'name' => $board->workspace->name,
                ...$this->workspaceBadge($board->workspace),
            ],
            'folder_path' => $this->folderPath($board),
        ])->values()->all();
    }

    /**
     * Saves the dashboard's shared filter: the "Type to filter" text, the People filter and the
     * Quick and Advanced filters of each connected board ("Filter" panel). A board's filter
     * uses that board's own column ids, the same filter state a board view saves, so the
     * Table widget applies it through the board's own server side filter.
     *
     * @param  array{search_query?: string|null, person_ids?: array<int, string|int>|null, board_filters?: array<int|string, mixed>|null}  $settings
     * @return array{search_query: string, person_ids: array<int, string>, board_filters: object}
     */
    public function updateSettings(WorkspaceNavigationItem $dashboard, array $settings): array
    {
        $connected_ids = $dashboard->dashboardBoards()->pluck('board_id')->map(fn ($id) => (string) $id)->all();
        $normalized = $this->normalizeSettings($settings, $connected_ids);

        // Other keys (e.g. `widgets_seeded`) stay as they were.
        $dashboard->update(['dashboard_settings' => [...($dashboard->dashboard_settings ?? []), ...$normalized]]);

        return [...$normalized, 'board_filters' => (object) $normalized['board_filters']];
    }

    /**
     * The saved filter of a dashboard, with defaults for a dashboard that never saved one.
     * `board_filters` is always a JSON object (board id to filter), even when empty.
     *
     * @return array{search_query: string, person_ids: array<int, string>, board_filters: object}
     */
    public function settings(WorkspaceNavigationItem $dashboard): array
    {
        return $this->presentSettings($dashboard->dashboard_settings ?? []);
    }

    /**
     * A saved filter (text, people and per board filters) cleaned for storage: only boards in
     * `$board_ids` keep their filter. Shared with a board's Dashboard tab.
     *
     * @param  array<string, mixed>  $settings
     * @param  array<int, string>  $board_ids
     * @return array{search_query: string, person_ids: array<int, string>, board_filters: array<string, mixed>}
     */
    public function normalizeSettings(array $settings, array $board_ids): array
    {
        return [
            'search_query' => trim((string) ($settings['search_query'] ?? '')),
            'person_ids' => collect($settings['person_ids'] ?? [])
                ->map(fn ($id) => (string) $id)
                ->unique()
                ->values()
                ->all(),
            'board_filters' => $this->normalizeBoardFilters($settings['board_filters'] ?? [], $board_ids),
        ];
    }

    /**
     * A stored filter as the page reads it, with defaults for one never saved.
     *
     * @param  array<string, mixed>  $settings
     * @return array{search_query: string, person_ids: array<int, string>, board_filters: object}
     */
    public function presentSettings(array $settings): array
    {
        $board_filters = is_array($settings['board_filters'] ?? null) ? $settings['board_filters'] : [];

        return [
            'search_query' => (string) ($settings['search_query'] ?? ''),
            'person_ids' => array_values(array_map('strval', $settings['person_ids'] ?? [])),
            'board_filters' => (object) array_map(fn ($filter) => [
                'quick_filter_selections' => (object) ($filter['quick_filter_selections'] ?? []),
                'advanced_filter_rows' => array_values($filter['advanced_filter_rows'] ?? []),
                'advanced_filter_operator' => ($filter['advanced_filter_operator'] ?? 'and') === 'or' ? 'or' : 'and',
            ], $board_filters),
        ];
    }

    /**
     * Keeps only the filters of boards still connected that narrow something: quick picks
     * without duplicates and complete, typed rules.
     *
     * @param  array<int|string, mixed>  $board_filters
     * @param  array<int, string>  $connected_ids
     * @return array<string, array{quick_filter_selections: array<string, array<int, string>>, advanced_filter_rows: array<int, array<string, mixed>>, advanced_filter_operator: string}>
     */
    private function normalizeBoardFilters(array $board_filters, array $connected_ids): array
    {
        $normalized = [];

        foreach ($board_filters as $board_id => $filter) {
            $board_id = (string) $board_id;
            if (! in_array($board_id, $connected_ids, true) || ! is_array($filter)) {
                continue;
            }

            $selections = collect($filter['quick_filter_selections'] ?? [])
                ->map(fn ($ids) => array_values(array_unique(array_map('strval', (array) $ids))))
                ->filter(fn (array $ids) => $ids !== [])
                ->all();

            $rows = collect($filter['advanced_filter_rows'] ?? [])
                ->filter(fn ($row) => is_array($row) && ! empty($row['column_id']) && ! empty($row['condition']))
                ->map(fn (array $row) => [
                    'id' => (string) ($row['id'] ?? ''),
                    'column_id' => (string) $row['column_id'],
                    'condition' => (string) $row['condition'],
                    'value' => (string) ($row['value'] ?? ''),
                    'values' => array_values(array_map('strval', (array) ($row['values'] ?? []))),
                    'is_disabled' => (bool) ($row['is_disabled'] ?? false),
                ])
                ->values()
                ->all();

            if ($selections === [] && $rows === []) {
                continue;
            }

            $normalized[$board_id] = [
                'quick_filter_selections' => $selections,
                'advanced_filter_rows' => $rows,
                'advanced_filter_operator' => ($filter['advanced_filter_operator'] ?? 'and') === 'or' ? 'or' : 'and',
            ];
        }

        return $normalized;
    }

    /**
     * Boards `$user` may open that can be stacked on a dashboard: real boards only, never a doc,
     * another dashboard, a workflow or the dashboard itself.
     *
     * @return Builder<WorkspaceNavigationItem>
     */
    private function connectableBoardsQuery(User $user, WorkspaceNavigationItem $dashboard): Builder
    {
        return VisibleBoards::query($user)
            ->boards()
            ->where('id', '!=', $dashboard->id);
    }

    /**
     * The folders from the workspace root down to the board, nearest last.
     *
     * @return array<int, array{id: int, label: string}>
     */
    private function folderPath(WorkspaceNavigationItem $board): array
    {
        $trail = [];
        $node = $board->parent;

        while ($node !== null) {
            array_unshift($trail, ['id' => $node->id, 'label' => $node->label]);
            $node = $node->relationLoaded('parent') ? $node->parent : null;
        }

        return $trail;
    }

    /**
     * What the dashboard needs to draw a workspace's small badge next to a board's name.
     *
     * @return array{mono: string|null, color: string|null, avatar_thumbnail_url: string|null}
     */
    private function workspaceBadge(Workspace $workspace): array
    {
        return [
            'mono' => $workspace->mono,
            'color' => $workspace->color,
            'avatar_thumbnail_url' => $workspace->avatar_thumbnail_url,
        ];
    }
}
