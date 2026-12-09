<?php

namespace App\Http\Controllers\Board;

use App\Enums\BoardViewType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Board\UpdateBoardChartRequest;
use App\Http\Requests\Dashboard\ShowDashboardWidgetDataRequest;
use App\Models\BoardView;
use App\Models\WorkspaceNavigationItem;
use App\Services\Board\BoardChartConfigService;
use App\Services\Dashboard\DashboardDataService;
use App\Support\BoardEditGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A board's Chart tab, like monday.com's chart view: the same engine as a dashboard Chart
 * widget (several Y axis columns, empty values left out, filters applied before anything is
 * added up), reading this board's Main table. Anyone who can open the board sees the chart
 * and may narrow it for themselves, saving its settings and filter for everyone takes content
 * access and an unlocked tab.
 */
class BoardChartViewController extends Controller
{
    public function __construct(
        private readonly BoardChartConfigService $chart_configs,
        private readonly DashboardDataService $data,
    ) {}

    /**
     * GET /api/boards/{item}/views/{board_view}/chart
     *
     * The tab's saved config (version 1 keys or version 2 `widget` settings), its saved filter
     * and whether the viewer may change them.
     */
    public function show(Request $request, WorkspaceNavigationItem $item, BoardView $board_view): JsonResponse
    {
        $this->ensureChartView($item, $board_view);

        return response()->json([
            'config' => (object) ($board_view->chart_config ?? []),
            'filter' => $this->chart_configs->presentFilter($board_view),
            'can_edit' => BoardEditGate::allows($item, $request->user()) && ! $board_view->is_locked,
        ]);
    }

    /**
     * GET /api/boards/{item}/views/{board_view}/chart/widget-data
     *
     * This board's Main table columns, groups and items, the payload the widget engine reads.
     */
    public function data(ShowDashboardWidgetDataRequest $request, WorkspaceNavigationItem $item, BoardView $board_view): Response
    {
        $this->ensureChartView($item, $board_view);

        return $this->data->respond(collect([$item]), $request->user(), $request->knownVersion());
    }

    /**
     * PUT /api/boards/{item}/views/{board_view}/chart
     *
     * Saves the chart settings and the filter everyone opening the tab starts from.
     */
    public function update(UpdateBoardChartRequest $request, WorkspaceNavigationItem $item, BoardView $board_view): JsonResponse
    {
        $this->ensureChartView($item, $board_view);
        BoardEditGate::authorize($item, $request->user());
        abort_if($board_view->is_locked, 423, 'This view is locked and can\'t be edited. Unlock it first.');

        $validated = $request->validated();
        $config = $this->chart_configs->save($item, $board_view, $validated['settings'], $validated['filter'] ?? null);

        return response()->json([
            'message' => 'Chart saved successfully.',
            'config' => $config,
            'filter' => $this->chart_configs->presentFilter($board_view->refresh()),
        ]);
    }

    private function ensureChartView(WorkspaceNavigationItem $item, BoardView $board_view): void
    {
        abort_if($board_view->board_id !== $item->id, 404);
        abort_if($board_view->view_type !== BoardViewType::Chart->value, 422, 'This view is not a chart.');
    }
}
