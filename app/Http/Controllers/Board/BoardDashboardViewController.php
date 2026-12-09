<?php

namespace App\Http\Controllers\Board;

use App\Enums\BoardViewType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Dashboard\DashboardWidgetController;
use App\Http\Requests\Dashboard\SaveDashboardWidgetLayoutRequest;
use App\Http\Requests\Dashboard\ShowDashboardWidgetDataRequest;
use App\Http\Requests\Dashboard\StoreDashboardWidgetRequest;
use App\Http\Requests\Dashboard\UpdateDashboardSettingsRequest;
use App\Http\Requests\Dashboard\UpdateDashboardWidgetRequest;
use App\Models\BoardView;
use App\Models\DashboardWidget;
use App\Models\User;
use App\Models\WorkspaceNavigationItem;
use App\Services\Dashboard\DashboardBoardService;
use App\Services\Dashboard\DashboardDataService;
use App\Services\Dashboard\DashboardWidgetService;
use App\Support\BoardEditGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A board's Dashboard or Chart tab ("+ > Dashboard" / "+ > Chart", like monday.com): widgets
 * on a grid that read this board's Main table, plus the filter everyone opening the tab
 * starts from. It runs on the same widget engine as a dashboard leaf
 * ({@see DashboardWidgetController}), the board is its only
 * data source, and the board's own permissions apply: anyone who can open the board sees the
 * widgets, changing them takes structure access and an unlocked tab.
 */
class BoardDashboardViewController extends Controller
{
    public function __construct(
        private readonly DashboardWidgetService $widgets,
        private readonly DashboardDataService $data,
        private readonly DashboardBoardService $dashboard_boards,
    ) {}

    /**
     * GET /api/boards/{item}/views/{board_view}/dashboard
     *
     * The tab's widgets, its saved filter and what the viewer may change.
     */
    public function show(Request $request, WorkspaceNavigationItem $item, BoardView $board_view): JsonResponse
    {
        $this->ensureDashboardView($item, $board_view);
        $user = $request->user();

        return response()->json([
            'data' => $this->widgets->widgets($board_view, $user),
            'settings' => $this->dashboard_boards->presentSettings($this->widgets->ownerSettings($board_view)),
            'can_edit' => $this->canEditWidgets($item, $board_view, $user),
            'can_save_filter' => BoardEditGate::allows($item, $user) && ! $board_view->is_locked,
            'max_widgets' => DashboardWidgetService::MAX_WIDGETS,
        ]);
    }

    /**
     * POST /api/boards/{item}/views/{board_view}/dashboard/widgets
     */
    public function store(StoreDashboardWidgetRequest $request, WorkspaceNavigationItem $item, BoardView $board_view): JsonResponse
    {
        $this->authorizeWidgets($item, $board_view, $request->user());

        $widget = $this->widgets->create(
            $board_view,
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
     * PATCH /api/boards/{item}/views/{board_view}/dashboard/widgets/{widget}
     */
    public function update(UpdateDashboardWidgetRequest $request, WorkspaceNavigationItem $item, BoardView $board_view, DashboardWidget $widget): JsonResponse
    {
        $this->authorizeWidgets($item, $board_view, $request->user());
        $this->ensureWidgetOf($board_view, $widget);

        return response()->json([
            'message' => 'Widget saved successfully.',
            'data' => $this->widgets->update($widget, $request->validated())->toPayload(),
        ]);
    }

    /**
     * POST /api/boards/{item}/views/{board_view}/dashboard/widgets/{widget}/duplicate
     */
    public function duplicate(Request $request, WorkspaceNavigationItem $item, BoardView $board_view, DashboardWidget $widget): JsonResponse
    {
        $this->authorizeWidgets($item, $board_view, $request->user());
        $this->ensureWidgetOf($board_view, $widget);

        return response()->json([
            'message' => 'Widget duplicated successfully.',
            'data' => $this->widgets->duplicate($board_view, $widget, $request->user())->toPayload(),
        ], 201);
    }

    /**
     * DELETE /api/boards/{item}/views/{board_view}/dashboard/widgets/{widget}
     */
    public function destroy(Request $request, WorkspaceNavigationItem $item, BoardView $board_view, DashboardWidget $widget): JsonResponse
    {
        $this->authorizeWidgets($item, $board_view, $request->user());
        $this->ensureWidgetOf($board_view, $widget);

        $widget->delete();

        return response()->json(['message' => 'Widget deleted successfully.']);
    }

    /**
     * PUT /api/boards/{item}/views/{board_view}/dashboard/widgets/layout
     */
    public function saveLayout(SaveDashboardWidgetLayoutRequest $request, WorkspaceNavigationItem $item, BoardView $board_view): JsonResponse
    {
        $this->authorizeWidgets($item, $board_view, $request->user());

        return response()->json([
            'message' => 'Layout saved successfully.',
            'data' => $this->widgets->saveLayout($board_view, $request->validated('layouts')),
        ]);
    }

    /**
     * GET /api/boards/{item}/views/{board_view}/dashboard/widget-data
     *
     * This board's Main table columns, groups and items, the same payload a dashboard leaf
     * builds for its connected boards.
     */
    public function data(ShowDashboardWidgetDataRequest $request, WorkspaceNavigationItem $item, BoardView $board_view): Response
    {
        $this->ensureDashboardView($item, $board_view);

        return $this->data->respond(collect([$item]), $request->user(), $request->knownVersion());
    }

    /**
     * PUT /api/boards/{item}/views/{board_view}/dashboard/settings
     *
     * Saves the filter (text, people and this board's filters) everyone opening the tab starts from.
     */
    public function updateSettings(UpdateDashboardSettingsRequest $request, WorkspaceNavigationItem $item, BoardView $board_view): JsonResponse
    {
        $this->ensureDashboardView($item, $board_view);
        BoardEditGate::authorize($item, $request->user());
        abort_if($board_view->is_locked, 423, 'This view is locked and can\'t be edited. Unlock it first.');

        $normalized = $this->dashboard_boards->normalizeSettings($request->validated(), [(string) $item->id]);

        // Other keys (e.g. `widgets_seeded`) stay as they were.
        $this->widgets->saveOwnerSettings($board_view, [...$this->widgets->ownerSettings($board_view), ...$normalized]);

        return response()->json([
            'message' => 'Dashboard filter saved successfully.',
            'settings' => [...$normalized, 'board_filters' => (object) $normalized['board_filters']],
        ]);
    }

    private function canEditWidgets(WorkspaceNavigationItem $item, BoardView $board_view, User $user): bool
    {
        return BoardEditGate::allowsStructure($item, $user) && ! $board_view->is_locked;
    }

    private function authorizeWidgets(WorkspaceNavigationItem $item, BoardView $board_view, User $user): void
    {
        $this->ensureDashboardView($item, $board_view);
        BoardEditGate::authorizeStructure($item, $user);
        abort_if($board_view->is_locked, 423, 'This view is locked and can\'t be edited. Unlock it first.');
    }

    private function ensureDashboardView(WorkspaceNavigationItem $item, BoardView $board_view): void
    {
        abort_if($board_view->board_id !== $item->id, 404);
        // Chart tabs are widgets views too, like monday's: they start with one Chart widget.
        abort_unless(in_array($board_view->view_type, [BoardViewType::Dashboard->value, BoardViewType::Chart->value], true), 422, 'This view is not a dashboard.');
    }

    private function ensureWidgetOf(BoardView $board_view, DashboardWidget $widget): void
    {
        abort_unless($widget->board_view_id === $board_view->id, 404, 'This widget is not on this dashboard.');
    }
}
