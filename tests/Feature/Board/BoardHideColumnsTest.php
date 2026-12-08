<?php

use App\Models\BoardColumn;
use App\Models\BoardExportJob;
use App\Models\BoardGroup;
use App\Models\BoardItem;
use App\Models\BoardItemValue;
use App\Models\BoardView;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Covers the toolbar's Hide columns panel: item and subitem columns share the tab's
 * `hidden_column_ids` list, hiding never touches the columns or their values, and the
 * export honors both scopes.
 */
function createHideColumnsBoard(): array
{
    $workspace = Workspace::factory()->create();
    $board = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
        'label' => 'Marketing Plan',
    ]);
    $group = BoardGroup::factory()->create(['board_id' => $board->id, 'name' => 'Q1', 'position' => 0]);
    $view = BoardView::findOrFail($group->board_view_id);

    $hideColumn = fn (string $scope, string $label, int $position) => BoardColumn::factory()->create([
        'board_id' => $board->id,
        'board_view_id' => $view->id,
        'scope' => $scope,
        'type' => BoardColumn::TYPE_TEXT,
        'label' => $label,
        'position' => $position,
    ]);

    return [
        'board' => $board,
        'group' => $group,
        'view' => $view,
        'goal' => $hideColumn(BoardColumn::SCOPE_ITEM, 'Goal', 1),
        'budget' => $hideColumn(BoardColumn::SCOPE_ITEM, 'Budget', 2),
        'sub_notes' => $hideColumn(BoardColumn::SCOPE_SUBITEM, 'Sub notes', 1),
        'sub_owner' => $hideColumn(BoardColumn::SCOPE_SUBITEM, 'Sub owner', 2),
    ];
}

/** @return array<int, string> every non empty cell of the export's first sheet */
function hideColumnsExportedCells(BoardExportJob $export_job): array
{
    $sheet = IOFactory::load(Storage::disk($export_job->disk)->path($export_job->file_path))->getSheet(0);

    return collect($sheet->toArray())->flatten()->filter()->map(fn ($value) => (string) $value)->values()->all();
}

beforeEach(function () {
    Storage::fake('local');
    config(['filesystems.default' => 'local']);
});

test('a view keeps hidden item and subitem columns in one list without touching the columns', function () {
    $board_data = createHideColumnsBoard();
    ['board' => $board, 'group' => $group, 'view' => $view] = $board_data;
    $item = BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id]);
    BoardItemValue::create(['item_id' => $item->id, 'column_id' => $board_data['goal']->id, 'value' => 'Grow']);
    $hidden_ids = [(string) $board_data['goal']->id, (string) $board_data['sub_notes']->id];

    $this->actingAs(User::factory()->create(), 'api')
        ->patchJson("/api/boards/{$board->id}/views/{$view->id}", ['hidden_column_ids' => $hidden_ids])
        ->assertOk();

    expect($view->fresh()->hidden_column_ids)->toBe($hidden_ids)
        ->and(BoardColumn::where('board_view_id', $view->id)->count())->toBe(4)
        ->and(BoardItemValue::where('column_id', $board_data['goal']->id)->value('value'))->toBe('Grow');
});

test('the export summary counts hidden item and subitem columns', function () {
    $board_data = createHideColumnsBoard();
    $board_data['view']->update(['hidden_column_ids' => [(string) $board_data['budget']->id, (string) $board_data['sub_owner']->id]]);

    $this->actingAs(User::factory()->create(), 'api')
        ->getJson("/api/boards/{$board_data['board']->id}/exports/summary")
        ->assertOk()
        ->assertJsonPath('data.columns', 2)
        ->assertJsonPath('data.subitem_columns', 2)
        ->assertJsonPath('data.hidden_columns', 2);
});

test('exporting without hidden columns also leaves out hidden subitem columns', function () {
    $board_data = createHideColumnsBoard();
    ['board' => $board, 'group' => $group, 'view' => $view] = $board_data;
    $parent = BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id, 'name' => 'Campaign']);
    BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id, 'parent_id' => $parent->id, 'name' => 'Banner']);
    $view->update(['hidden_column_ids' => [(string) $board_data['sub_notes']->id]]);

    $this->actingAs(User::factory()->create(), 'api')
        ->postJson("/api/boards/{$board->id}/exports", ['layout' => 'grouped', 'include_hidden_columns' => false])
        ->assertAccepted();

    $cells = hideColumnsExportedCells(BoardExportJob::firstOrFail());

    expect($cells)->toContain('Sub owner', 'Goal', 'Budget')
        ->and($cells)->not->toContain('Sub notes');
});
