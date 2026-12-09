<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Requests\Dashboard\SaveDashboardWidgetLayoutRequest;
use App\Http\Requests\Dashboard\ShowDashboardWidgetDataRequest;
use App\Http\Requests\Dashboard\StoreDashboardWidgetRequest;
use App\Http\Requests\Dashboard\UpdateDashboardWidgetRequest;
use App\Models\DashboardWidget;
use App\Models\WorkspaceNavigationItem;
use App\Services\Dashboard\DashboardDataService;
use App\Services\Dashboard\DashboardWidgetService;
use App\Support\BoardEditGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A dashboard's widgets, like monday.com's "Add widget": list, add, rename, change settings,
 * duplicate, delete and move them on the grid, plus the board data every widget reads.
 * Anyone who can open the dashboard sees its widgets; changing them takes the same right as
 * changing its connected boards.
 */
class DashboardWidgetController extends Controller
{
    public function __construct(
        private readonly DashboardWidgetService $widgets,
        private readonly DashboardDataService $data,
    ) {}

    /**
     * GET /api/dashboards/{item}/widgets
     */
    public function index(Request $request, WorkspaceNavigationItem $item): JsonResponse
    {
        $this->ensureDashboard($item);

        return response()->json([
            'data' => $this->widgets->widgets($item, $request->user()),
            'can_edit' => BoardEditGate::allowsStructure($item, $request->user()),
            'max_widgets' => DashboardWidgetService::MAX_WIDGETS,
        ]);
    }

    /**
     * POST /api/dashboards/{item}/widgets
     */
    public function store(StoreDashboardWidgetRequest $request, WorkspaceNavigationItem $item): JsonResponse
    {
        $this->ensureDashboard($item);
        BoardEditGate::authorizeStructure($item, $request->user());

        $widget = $this->widgets->create(
            $item,
            $request->user(),
            $request->validated('kind'),
            $request->validated('title'),
            $request->validated('settings'),
            $request->validated('layout'),
        );

        return response()->json([
            'message' => 'Widget added successfully.',
            'data' => $widget->toPayload(),
        ], 201);
    }

    /**
     * PATCH /api/dashboards/{item}/widgets/{widget}
     */
    public function update(UpdateDashboardWidgetRequest $request, WorkspaceNavigationItem $item, DashboardWidget $widget): JsonResponse
    {
        $this->ensureWidgetOf($item, $widget);
        BoardEditGate::authorizeStructure($item, $request->user());

        return response()->json([
            'message' => 'Widget saved successfully.',
            'data' => $this->widgets->update($widget, $request->validated())->toPayload(),
        ]);
    }

    /**
     * POST /api/dashboards/{item}/widgets/{widget}/duplicate
     */
    public function duplicate(Request $request, WorkspaceNavigationItem $item, DashboardWidget $widget): JsonResponse
    {
        $this->ensureWidgetOf($item, $widget);
        BoardEditGate::authorizeStructure($item, $request->user());

        return response()->json([
            'message' => 'Widget duplicated successfully.',
            'data' => $this->widgets->duplicate($item, $widget, $request->user())->toPayload(),
        ], 201);
    }

    /**
     * DELETE /api/dashboards/{item}/widgets/{widget}
     */
    public function destroy(Request $request, WorkspaceNavigationItem $item, DashboardWidget $widget): JsonResponse
    {
        $this->ensureWidgetOf($item, $widget);
        BoardEditGate::authorizeStructure($item, $request->user());

        $widget->delete();

        return response()->json(['message' => 'Widget deleted successfully.']);
    }

    /**
     * PUT /api/dashboards/{item}/widgets/layout
     *
     * Where every widget sits after a drag or a resize on the grid.
     */
    public function saveLayout(SaveDashboardWidgetLayoutRequest $request, WorkspaceNavigationItem $item): JsonResponse
    {
        $this->ensureDashboard($item);
        BoardEditGate::authorizeStructure($item, $request->user());

        return response()->json([
            'message' => 'Layout saved successfully.',
            'data' => $this->widgets->saveLayout($item, $request->validated('layouts')),
        ]);
    }

    /**
     * GET /api/dashboards/{item}/widget-data
     *
     * The connected boards' columns, tables and items every widget reads.
     */
    public function data(ShowDashboardWidgetDataRequest $request, WorkspaceNavigationItem $item): Response
    {
        $this->ensureDashboard($item);

        $user = $request->user();

        return $this->data->respond($this->data->visibleBoards($item, $user), $user, $request->knownVersion());
    }

    private function ensureDashboard(WorkspaceNavigationItem $item): void
    {
        abort_unless($item->isDashboard(), 404, 'This item is not a dashboard.');
    }

    private function ensureWidgetOf(WorkspaceNavigationItem $item, DashboardWidget $widget): void
    {
        $this->ensureDashboard($item);
        abort_unless($widget->dashboard_id === $item->id, 404, 'This widget is not on this dashboard.');
    }
}
