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
     * Saves the dashboard's shared filter: the "Type to filter" text and the People filter.
     *
     * @param  array{search_query?: string|null, person_ids?: array<int, string|int>|null}  $settings
     * @return array{search_query: string, person_ids: array<int, string>}
     */
    public function updateSettings(WorkspaceNavigationItem $dashboard, array $settings): array
    {
        $normalized = [
            'search_query' => trim((string) ($settings['search_query'] ?? '')),
            'person_ids' => collect($settings['person_ids'] ?? [])
                ->map(fn ($id) => (string) $id)
                ->unique()
                ->values()
                ->all(),
        ];

        // Other keys (e.g. `widgets_seeded`) stay as they were.
        $dashboard->update(['dashboard_settings' => [...($dashboard->dashboard_settings ?? []), ...$normalized]]);

        return $normalized;
    }

    /**
     * The saved filter of a dashboard, with defaults for a dashboard that never saved one.
     *
     * @return array{search_query: string, person_ids: array<int, string>}
     */
    public function settings(WorkspaceNavigationItem $dashboard): array
    {
        $settings = $dashboard->dashboard_settings ?? [];

        return [
            'search_query' => (string) ($settings['search_query'] ?? ''),
            'person_ids' => array_values(array_map('strval', $settings['person_ids'] ?? [])),
        ];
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
