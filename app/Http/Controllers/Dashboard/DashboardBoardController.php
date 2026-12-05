<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Requests\Dashboard\SyncDashboardBoardsRequest;
use App\Http\Requests\Dashboard\UpdateDashboardSettingsRequest;
use App\Models\WorkspaceNavigationItem;
use App\Services\Dashboard\DashboardBoardService;
use App\Support\BoardEditGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A dashboard's "Connect boards", like monday.com: which boards it stacks, the boards that
 * could be added, and its shared filter (text and people). The boards themselves keep being
 * read and edited through their own `boards/{item}` endpoints, so their permissions apply.
 */
class DashboardBoardController extends Controller
{
    public function __construct(private readonly DashboardBoardService $dashboard_boards) {}

    /**
     * GET /api/dashboards/{item}/boards
     */
    public function index(Request $request, WorkspaceNavigationItem $item): JsonResponse
    {
        $this->ensureDashboard($item);

        return response()->json([
            'data' => $this->dashboard_boards->connectedBoards($item, $request->user()),
            'settings' => $this->dashboard_boards->settings($item),
            'can_edit' => BoardEditGate::allowsStructure($item, $request->user()),
            'max_boards' => DashboardBoardService::MAX_CONNECTED_BOARDS,
        ]);
    }

    /**
     * PUT /api/dashboards/{item}/boards
     *
     * The "Connect boards" dialog's Save: the full, ordered list of connected boards.
     */
    public function sync(SyncDashboardBoardsRequest $request, WorkspaceNavigationItem $item): JsonResponse
    {
        $this->ensureDashboard($item);
        BoardEditGate::authorizeStructure($item, $request->user());

        $this->dashboard_boards->sync($item, $request->validated('board_ids'), $request->user());

        return response()->json([
            'message' => 'Connected boards saved successfully.',
            'data' => $this->dashboard_boards->connectedBoards($item, $request->user()),
        ]);
    }

    /**
     * GET /api/dashboards/{item}/board-options?search=
     */
    public function options(Request $request, WorkspaceNavigationItem $item): JsonResponse
    {
        $this->ensureDashboard($item);

        return response()->json([
            'data' => $this->dashboard_boards->boardOptions($item, $request->user(), (string) $request->query('search', '')),
        ]);
    }

    /**
     * PUT /api/dashboards/{item}/settings
     *
     * Saves the filter (text and people) everyone opening the dashboard starts from.
     */
    public function updateSettings(UpdateDashboardSettingsRequest $request, WorkspaceNavigationItem $item): JsonResponse
    {
        $this->ensureDashboard($item);
        BoardEditGate::authorize($item, $request->user());

        return response()->json([
            'message' => 'Dashboard filter saved successfully.',
            'settings' => $this->dashboard_boards->updateSettings($item, $request->validated()),
        ]);
    }

    private function ensureDashboard(WorkspaceNavigationItem $item): void
    {
        abort_unless($item->isDashboard(), 404, 'This item is not a dashboard.');
    }
}
