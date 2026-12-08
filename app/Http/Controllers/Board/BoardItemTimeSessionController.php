<?php

namespace App\Http\Controllers\Board;

use App\Exports\BoardItemTimeSessionsExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Board\StoreBoardItemTimeSessionRequest;
use App\Http\Requests\Board\UpdateBoardItemTimeSessionRequest;
use App\Http\Resources\BoardItemTimeSessionResource;
use App\Models\BoardColumn;
use App\Models\BoardItem;
use App\Models\BoardItemTimeSession;
use App\Models\User;
use App\Models\WorkspaceNavigationItem;
use App\Services\Board\ColumnPermissionService;
use App\Services\Board\TimeTrackingSessionService;
use App\Support\BoardEditGate;
use App\Support\BoardMembers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The Time Tracking Log of one Time Tracking cell, like monday.com: its sessions, adding one by
 * hand, editing or deleting one, clearing them all and exporting them to Excel. Every change
 * answers with the whole log and the cell's new value, so the cell total updates at once.
 *
 * Anyone who can edit the item works on their own sessions. Board owners (the `full` edit level)
 * may also log time for other board members and change anyone's sessions.
 */
class BoardItemTimeSessionController extends Controller
{
    public function __construct(
        private readonly TimeTrackingSessionService $sessions,
        private readonly ColumnPermissionService $column_permissions,
    ) {}

    /**
     * GET /api/boards/{item}/items/{board_item}/time-tracking/{column}/sessions
     */
    public function index(Request $request, WorkspaceNavigationItem $item, BoardItem $board_item, BoardColumn $column): JsonResponse
    {
        $this->ensureCell($item, $board_item, $column, $request->user());

        $value = $this->sessions->reconcile($board_item, $column);

        return $this->logResponse($request, $item, $board_item, $column, $value);
    }

    /**
     * POST /api/boards/{item}/items/{board_item}/time-tracking/{column}/sessions
     */
    public function store(StoreBoardItemTimeSessionRequest $request, WorkspaceNavigationItem $item, BoardItem $board_item, BoardColumn $column): JsonResponse
    {
        $this->ensureCell($item, $board_item, $column);
        $this->authorizeEdit($request->user(), $item, $board_item, $column);

        $validated = $request->validated();
        $actor = $request->user();
        $owner = $actor;
        $owner_id = isset($validated['user_id']) ? (int) $validated['user_id'] : $actor->id;
        if ($owner_id !== $actor->id) {
            $this->ensureCanManageOthers($item, $actor);
            if (! BoardMembers::includes($item, $owner_id)) {
                throw ValidationException::withMessages(['user_id' => 'This person is not a member of the board.']);
            }
            $owner = User::findOrFail($owner_id);
        }

        $result = $this->sessions->addManual(
            $board_item,
            $column,
            $owner,
            Carbon::parse($validated['started_at'])->utc(),
            Carbon::parse($validated['ended_at'])->utc(),
            $actor,
            $validated['client_request_id'] ?? null,
        );

        return $this->logResponse($request, $item, $board_item, $column, $result['value'], 'Session added successfully.', $result['created'] ? 201 : 200);
    }

    /**
     * PATCH /api/boards/{item}/items/{board_item}/time-tracking/{column}/sessions/{session}
     */
    public function update(UpdateBoardItemTimeSessionRequest $request, WorkspaceNavigationItem $item, BoardItem $board_item, BoardColumn $column, BoardItemTimeSession $session): JsonResponse
    {
        $this->ensureSession($item, $board_item, $column, $session);
        $this->authorizeEdit($request->user(), $item, $board_item, $column);
        $this->ensureCanChangeSession($item, $request->user(), $session);

        $validated = $request->validated();
        $value = $this->sessions->update(
            $session,
            $board_item,
            $column,
            Carbon::parse($validated['started_at'])->utc(),
            Carbon::parse($validated['ended_at'])->utc(),
            $request->user(),
        );

        return $this->logResponse($request, $item, $board_item, $column, $value, 'Session updated successfully.');
    }

    /**
     * DELETE /api/boards/{item}/items/{board_item}/time-tracking/{column}/sessions/{session}
     */
    public function destroy(Request $request, WorkspaceNavigationItem $item, BoardItem $board_item, BoardColumn $column, BoardItemTimeSession $session): JsonResponse
    {
        $this->ensureSession($item, $board_item, $column, $session);
        $this->authorizeEdit($request->user(), $item, $board_item, $column);
        $this->ensureCanChangeSession($item, $request->user(), $session);

        $value = $this->sessions->delete($session, $board_item, $column);

        return $this->logResponse($request, $item, $board_item, $column, $value, 'Session deleted successfully.');
    }

    /**
     * DELETE /api/boards/{item}/items/{board_item}/time-tracking/{column}/sessions
     *
     * The log's "Clear". Someone who is not a board owner may only clear a log holding nothing
     * but their own sessions.
     */
    public function clear(Request $request, WorkspaceNavigationItem $item, BoardItem $board_item, BoardColumn $column): JsonResponse
    {
        $this->ensureCell($item, $board_item, $column);
        $this->authorizeEdit($request->user(), $item, $board_item, $column);

        $user = $request->user();
        if (! $this->canManageOthers($item, $user)) {
            $has_others = BoardItemTimeSession::where('item_id', $board_item->id)
                ->where('column_id', $column->id)
                ->whereNotNull('user_id')
                ->where('user_id', '!=', $user->id)
                ->exists();
            abort_if($has_others, 403, 'Only board owners can clear time tracked by other people.');
        }

        $value = $this->sessions->clear($board_item, $column);

        return $this->logResponse($request, $item, $board_item, $column, $value, 'Time tracking cleared successfully.');
    }

    /**
     * GET /api/boards/{item}/items/{board_item}/time-tracking/{column}/sessions/export?timezone=
     */
    public function export(Request $request, WorkspaceNavigationItem $item, BoardItem $board_item, BoardColumn $column): BinaryFileResponse
    {
        $this->ensureCell($item, $board_item, $column, $request->user());
        $validated = $request->validate(['timezone' => ['sometimes', 'nullable', 'timezone:all']]);

        $this->sessions->reconcile($board_item, $column);
        $sessions = $this->sessions->sessions($board_item, $column);
        $filename = (Str::slug($board_item->name, '_') ?: 'item').'_time_tracking.xlsx';

        return Excel::download(
            new BoardItemTimeSessionsExport($board_item->name, (string) $column->label, $sessions, $validated['timezone'] ?? 'UTC'),
            $filename,
        );
    }

    /**
     * The column must be a Time Tracking column of the item's own table and row kind.
     */
    private function ensureCell(WorkspaceNavigationItem $item, BoardItem $board_item, BoardColumn $column, ?User $viewer = null): void
    {
        abort_if($board_item->board_id !== $item->id || $column->board_id !== $item->id, 404);
        abort_if($viewer !== null && ! $this->column_permissions->canView($column, $viewer, $item), 404);
        abort_if($column->type !== BoardColumn::TYPE_TIME_TRACKING, 422, 'This column is not a time tracking column.');

        $board_item->loadMissing('group');
        abort_if($board_item->group?->board_view_id !== $column->board_view_id, 404);
        $scope = $board_item->parent_id === null ? BoardColumn::SCOPE_ITEM : BoardColumn::SCOPE_SUBITEM;
        abort_if($column->scope !== $scope, 422, 'This column belongs to another kind of row.');
    }

    private function ensureSession(WorkspaceNavigationItem $item, BoardItem $board_item, BoardColumn $column, BoardItemTimeSession $session): void
    {
        $this->ensureCell($item, $board_item, $column);
        abort_if($session->item_id !== $board_item->id || $session->column_id !== $column->id, 404);
    }

    private function authorizeEdit(User $user, WorkspaceNavigationItem $item, BoardItem $board_item, BoardColumn $column): void
    {
        BoardEditGate::authorizeItem($item, $user, $board_item);
        $this->column_permissions->authorizeEdit($item, $user, [$column->id]);
    }

    private function canManageOthers(WorkspaceNavigationItem $item, User $user): bool
    {
        return BoardEditGate::level($item, $user) === BoardEditGate::LEVEL_FULL;
    }

    private function ensureCanManageOthers(WorkspaceNavigationItem $item, User $user): void
    {
        abort_unless($this->canManageOthers($item, $user), 403, 'Only board owners can log time for other people.');
    }

    /**
     * Your own sessions, and sessions of nobody in particular (time tracked before the log
     * existed), are yours to change. Other people's need a board owner.
     */
    private function ensureCanChangeSession(WorkspaceNavigationItem $item, User $user, BoardItemTimeSession $session): void
    {
        if ($session->user_id === null || $session->user_id === $user->id) {
            return;
        }

        abort_unless($this->canManageOthers($item, $user), 403, 'Only board owners can change time tracked by other people.');
    }

    /**
     * @param  array<string, mixed>|null  $value
     */
    private function logResponse(Request $request, WorkspaceNavigationItem $item, BoardItem $board_item, BoardColumn $column, ?array $value, ?string $message = null, int $status = 200): JsonResponse
    {
        $user = $request->user();
        $can_edit = BoardEditGate::allowsItem($item, $user, $board_item) && $this->column_permissions->canEdit($column, $user, $item);

        return response()->json(array_filter([
            'message' => $message,
            'sessions' => BoardItemTimeSessionResource::collection($this->sessions->sessions($board_item, $column)),
            'value' => $value ?? ['seconds' => 0, 'running_since' => null],
            'can_edit' => $can_edit,
            'can_manage_others' => $can_edit && $this->canManageOthers($item, $user),
            'max_session_seconds' => TimeTrackingSessionService::MAX_MANUAL_SECONDS,
        ], fn ($entry) => $entry !== null), $status);
    }
}
