<?php

use App\Models\BoardColumn;
use App\Models\BoardExportJob;
use App\Models\BoardGroup;
use App\Models\BoardItem;
use App\Models\BoardItemValue;
use App\Models\BoardView;
use App\Models\BoardViewUserState;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use App\Services\Board\BoardDuplicationService;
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

/** A user who belongs to the board's workspace, which the personal state endpoints require. */
function hideColumnsMember(WorkspaceNavigationItem $board): User
{
    $user = User::factory()->create();
    $board->workspace->users()->attach($user->id, ['role' => 'member']);

    return $user;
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

test('exporting with hidden columns keeps hidden item and subitem columns', function () {
    $board_data = createHideColumnsBoard();
    ['board' => $board, 'group' => $group, 'view' => $view] = $board_data;
    $parent = BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id, 'name' => 'Campaign']);
    BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id, 'parent_id' => $parent->id, 'name' => 'Banner']);
    $view->update(['hidden_column_ids' => [(string) $board_data['goal']->id, (string) $board_data['sub_notes']->id]]);

    $this->actingAs(User::factory()->create(), 'api')
        ->postJson("/api/boards/{$board->id}/exports", ['layout' => 'grouped', 'include_hidden_columns' => true])
        ->assertAccepted();

    expect(hideColumnsExportedCells(BoardExportJob::firstOrFail()))->toContain('Goal', 'Budget', 'Sub notes', 'Sub owner');
});

test('exporting without hidden columns leaves out hidden item columns', function () {
    $board_data = createHideColumnsBoard();
    ['board' => $board, 'group' => $group, 'view' => $view] = $board_data;
    BoardItem::factory()->create(['board_id' => $board->id, 'group_id' => $group->id, 'name' => 'Campaign']);
    $view->update(['hidden_column_ids' => [(string) $board_data['goal']->id]]);

    $this->actingAs(User::factory()->create(), 'api')
        ->postJson("/api/boards/{$board->id}/exports", ['layout' => 'flat', 'include_subitems' => false, 'include_hidden_columns' => false])
        ->assertAccepted();

    $cells = hideColumnsExportedCells(BoardExportJob::firstOrFail());

    expect($cells)->toContain('Budget', 'Campaign')
        ->and($cells)->not->toContain('Goal');
});

test('the views index returns each view with its own hidden columns', function () {
    $board_data = createHideColumnsBoard();
    ['board' => $board, 'view' => $view] = $board_data;
    $filter_view = BoardView::factory()->create([
        'board_id' => $board->id,
        'source_view_id' => $view->id,
        'hidden_column_ids' => [(string) $board_data['sub_owner']->id],
    ]);
    $view->update(['hidden_column_ids' => [(string) $board_data['goal']->id]]);

    $views = collect($this->actingAs(hideColumnsMember($board), 'api')
        ->getJson("/api/boards/{$board->id}/views")
        ->assertOk()
        ->json('data'))->keyBy('id');

    expect($views[$view->id]['hidden_column_ids'])->toBe([(string) $board_data['goal']->id])
        ->and($views[$filter_view->id]['hidden_column_ids'])->toBe([(string) $board_data['sub_owner']->id]);
});

test('hiding columns in one view leaves the other views of the board alone', function () {
    $board_data = createHideColumnsBoard();
    ['board' => $board, 'view' => $view] = $board_data;
    $filter_view = BoardView::factory()->create(['board_id' => $board->id, 'source_view_id' => $view->id]);

    $this->actingAs(User::factory()->create(), 'api')
        ->patchJson("/api/boards/{$board->id}/views/{$filter_view->id}", ['hidden_column_ids' => [(string) $board_data['sub_notes']->id]])
        ->assertOk()
        ->assertJsonPath('view.hidden_column_ids', [(string) $board_data['sub_notes']->id]);

    expect($view->fresh()->hidden_column_ids)->toBeNull();
});

test('showing every column again clears the saved list', function () {
    $board_data = createHideColumnsBoard();
    ['board' => $board, 'view' => $view] = $board_data;
    $view->update(['hidden_column_ids' => [(string) $board_data['goal']->id, (string) $board_data['sub_notes']->id]]);

    $this->actingAs(User::factory()->create(), 'api')
        ->patchJson("/api/boards/{$board->id}/views/{$view->id}", ['hidden_column_ids' => []])
        ->assertOk()
        ->assertJsonPath('view.hidden_column_ids', []);

    expect($view->fresh()->hidden_column_ids)->toBe([]);
});

test('a locked view refuses hidden column changes but the viewer can still remember their own', function () {
    $board_data = createHideColumnsBoard();
    ['board' => $board, 'view' => $view] = $board_data;
    $view->update(['is_locked' => true]);
    $user = hideColumnsMember($board);
    $hidden_ids = [(string) $board_data['budget']->id, (string) $board_data['sub_owner']->id];

    $this->actingAs($user, 'api')
        ->patchJson("/api/boards/{$board->id}/views/{$view->id}", ['hidden_column_ids' => $hidden_ids])
        ->assertStatus(423);
    expect($view->fresh()->hidden_column_ids)->toBeNull();

    $this->actingAs($user, 'api')
        ->putJson("/api/boards/{$board->id}/views/{$view->id}/personal-state", [
            'filter_state' => null,
            'sort_state' => [],
            'hidden_column_ids' => $hidden_ids,
            'group_by_option_id' => null,
        ])
        ->assertOk()
        ->assertJsonPath('personal_state.hidden_column_ids', $hidden_ids);

    $this->actingAs($user, 'api')
        ->getJson("/api/boards/{$board->id}/views")
        ->assertOk()
        ->assertJsonPath("personal_states.{$view->id}.hidden_column_ids", $hidden_ids);
});

test('remembered hidden columns belong to one viewer only', function () {
    $board_data = createHideColumnsBoard();
    ['board' => $board, 'view' => $view] = $board_data;
    $owner = hideColumnsMember($board);

    $this->actingAs($owner, 'api')
        ->putJson("/api/boards/{$board->id}/views/{$view->id}/personal-state", [
            'filter_state' => null,
            'sort_state' => [],
            'hidden_column_ids' => [(string) $board_data['goal']->id],
            'group_by_option_id' => null,
        ])
        ->assertOk();

    expect($this->actingAs(hideColumnsMember($board), 'api')->getJson("/api/boards/{$board->id}/views")->json('personal_states'))->toBe([])
        ->and($view->fresh()->hidden_column_ids)->toBeNull();
});

test('remembering hidden columns is closed to people outside the workspace', function () {
    $board_data = createHideColumnsBoard();
    ['board' => $board, 'view' => $view] = $board_data;

    $this->actingAs(User::factory()->create(), 'api')
        ->putJson("/api/boards/{$board->id}/views/{$view->id}/personal-state", [
            'filter_state' => null,
            'sort_state' => [],
            'hidden_column_ids' => [(string) $board_data['goal']->id],
            'group_by_option_id' => null,
        ])
        ->assertForbidden();

    expect(BoardViewUserState::query()->count())->toBe(0);
});

test('remembered hidden columns are validated', function (mixed $hidden_column_ids) {
    $board_data = createHideColumnsBoard();
    ['board' => $board, 'view' => $view] = $board_data;

    $this->actingAs(hideColumnsMember($board), 'api')
        ->putJson("/api/boards/{$board->id}/views/{$view->id}/personal-state", [
            'filter_state' => null,
            'sort_state' => [],
            'hidden_column_ids' => $hidden_column_ids,
            'group_by_option_id' => null,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('hidden_column_ids');
})->with([
    'not a list' => ['goal'],
    'too many ids' => [array_map('strval', range(1, 501))],
]);

test('remembered hidden column ids must be short strings', function () {
    $board_data = createHideColumnsBoard();
    ['board' => $board, 'view' => $view] = $board_data;

    $this->actingAs(hideColumnsMember($board), 'api')
        ->putJson("/api/boards/{$board->id}/views/{$view->id}/personal-state", [
            'filter_state' => null,
            'sort_state' => [],
            'hidden_column_ids' => [str_repeat('9', 65)],
            'group_by_option_id' => null,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('hidden_column_ids.0');
});

test('duplicating a view keeps its hidden item and subitem columns', function () {
    $board_data = createHideColumnsBoard();
    ['board' => $board, 'view' => $view] = $board_data;
    $hidden_ids = [(string) $board_data['goal']->id, (string) $board_data['sub_notes']->id];
    $view->update(['hidden_column_ids' => $hidden_ids]);

    $this->actingAs(User::factory()->create(), 'api')
        ->postJson("/api/boards/{$board->id}/views/{$view->id}/duplicate", ['label' => 'Main table (copy)'])
        ->assertCreated()
        ->assertJsonPath('view.hidden_column_ids', $hidden_ids);
});

test('duplicating a whole board points hidden subitem columns at the copied columns', function () {
    $board_data = createHideColumnsBoard();
    ['board' => $board, 'view' => $view] = $board_data;
    $view->update(['hidden_column_ids' => [(string) $board_data['goal']->id, (string) $board_data['sub_notes']->id]]);
    $target_board = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $board->workspace_id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
    ]);

    app(BoardDuplicationService::class)->duplicateAllViews($board, $target_board);

    $copied_view = BoardView::where('board_id', $target_board->id)->where('is_primary', true)->firstOrFail();
    $copied_goal = BoardColumn::where('board_view_id', $copied_view->id)->where('label', 'Goal')->firstOrFail();
    $copied_notes = BoardColumn::where('board_view_id', $copied_view->id)->where('label', 'Sub notes')->firstOrFail();

    expect($copied_view->hidden_column_ids)->toBe([(string) $copied_goal->id, (string) $copied_notes->id])
        ->and($copied_notes->scope)->toBe(BoardColumn::SCOPE_SUBITEM);
});

test('a hidden column that was deleted later does not count as hidden', function () {
    $board_data = createHideColumnsBoard();
    ['board' => $board, 'view' => $view] = $board_data;
    $view->update(['hidden_column_ids' => [(string) $board_data['goal']->id, (string) $board_data['sub_notes']->id]]);
    $board_data['goal']->delete();

    $this->actingAs(User::factory()->create(), 'api')
        ->getJson("/api/boards/{$board->id}/exports/summary")
        ->assertOk()
        ->assertJsonPath('data.columns', 1)
        ->assertJsonPath('data.hidden_columns', 1);
});

test('a column added after hiding others is visible by default', function () {
    $board_data = createHideColumnsBoard();
    ['board' => $board, 'view' => $view] = $board_data;
    $view->update(['hidden_column_ids' => [(string) $board_data['goal']->id]]);
    BoardColumn::factory()->create([
        'board_id' => $board->id,
        'board_view_id' => $view->id,
        'scope' => BoardColumn::SCOPE_ITEM,
        'type' => BoardColumn::TYPE_TEXT,
        'label' => 'Audience',
        'position' => 3,
    ]);

    $this->actingAs(User::factory()->create(), 'api')
        ->getJson("/api/boards/{$board->id}/exports/summary")
        ->assertOk()
        ->assertJsonPath('data.columns', 3)
        ->assertJsonPath('data.hidden_columns', 1);
});
