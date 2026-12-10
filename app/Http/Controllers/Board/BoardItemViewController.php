<?php

namespace App\Http\Controllers\Board;

use App\Http\Controllers\Controller;
use App\Http\Requests\Board\StoreBoardItemViewRequest;
use App\Http\Requests\Board\UpdateBoardItemViewRequest;
use App\Models\BoardItemView;
use App\Models\WorkspaceNavigationItem;
use App\Support\BoardEditGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The views a board adds to its item drawer ("Add view"), shown as tabs after
 * Updates, Activity Log and Files on every item of the board and listed in
 * the drawer's "All" menu. Anyone who can open the board reads them, only
 * people who may change the board's structure add, rename or remove them.
 */
class BoardItemViewController extends Controller
{
    /** Default tab names, used when "Add view" sends no label. */
    private const DEFAULT_LABELS = [
        BoardItemView::KIND_ITEM_CARD => 'Item Card',
        BoardItemView::KIND_ITEM_DESCRIPTION => 'Item description',
        BoardItemView::KIND_FILE_GALLERY => 'File gallery',
        BoardItemView::KIND_INFO_BOXES => 'Info Boxes',
        BoardItemView::KIND_DEPENDENCIES => 'Dependencies',
        BoardItemView::KIND_AUTOMATIONS => 'Automations',
    ];

    /**
     * GET /api/boards/{item}/item-views
     */
    public function index(WorkspaceNavigationItem $item): JsonResponse
    {
        $views = BoardItemView::where('board_id', $item->id)->orderBy('position')->orderBy('id')->get();

        return response()->json(['data' => $views->map->toPayload()->values()]);
    }

    /**
     * POST /api/boards/{item}/item-views
     */
    public function store(StoreBoardItemViewRequest $request, WorkspaceNavigationItem $item): JsonResponse
    {
        BoardEditGate::authorizeStructure($item, $request->user());

        $count = BoardItemView::where('board_id', $item->id)->count();
        if ($count >= BoardItemView::MAX_PER_BOARD) {
            throw ValidationException::withMessages(['kind' => 'This item already has the most views it can hold. Remove one to add another.']);
        }

        $kind = $request->validated('kind');
        $label = trim((string) $request->validated('label'));

        $view = BoardItemView::create([
            'board_id' => $item->id,
            'kind' => $kind,
            'label' => Str::limit($label !== '' ? $label : self::DEFAULT_LABELS[$kind], 80, ''),
            'position' => ((int) BoardItemView::where('board_id', $item->id)->max('position')) + 1,
            'created_by' => $request->user()->id,
        ]);

        return response()->json(['data' => $view->toPayload()], 201);
    }

    /**
     * PATCH /api/boards/{item}/item-views/{item_view}
     */
    public function update(UpdateBoardItemViewRequest $request, WorkspaceNavigationItem $item, BoardItemView $item_view): JsonResponse
    {
        $this->ensureBelongsToBoard($item, $item_view);
        BoardEditGate::authorizeStructure($item, $request->user());

        $item_view->update(['label' => trim($request->validated('label'))]);

        return response()->json(['data' => $item_view->toPayload()]);
    }

    /**
     * DELETE /api/boards/{item}/item-views/{item_view}
     */
    public function destroy(Request $request, WorkspaceNavigationItem $item, BoardItemView $item_view): JsonResponse
    {
        $this->ensureBelongsToBoard($item, $item_view);
        BoardEditGate::authorizeStructure($item, $request->user());

        $item_view->delete();

        return response()->json(['message' => 'View removed.']);
    }

    private function ensureBelongsToBoard(WorkspaceNavigationItem $item, BoardItemView $item_view): void
    {
        abort_unless($item_view->board_id === $item->id, 404);
    }
}
