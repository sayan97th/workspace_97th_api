<?php

use App\Models\BoardColumn;
use App\Models\BoardView;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use App\Services\Board\BoardDuplicationService;

/**
 * @return array{0: WorkspaceNavigationItem, 1: BoardView, 2: BoardColumn, 3: BoardColumn}
 */
function createDeadlineTestBoard(): array
{
    $workspace = Workspace::factory()->create();
    $board = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
    ]);
    $view = BoardView::factory()->create(['board_id' => $board->id, 'is_primary' => true, 'label' => 'Main table']);
    $status = BoardColumn::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'type' => BoardColumn::TYPE_STATUS]);
    $date = BoardColumn::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'type' => BoardColumn::TYPE_DATE]);

    return [$board, $view, $status, $date];
}

test('a Date column saves its deadline mode with a Status column and done labels', function () {
    $user = User::factory()->create();
    [$board, , $status, $date] = createDeadlineTestBoard();

    $response = $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/columns/{$date->id}", [
        'config' => ['deadline' => ['enabled' => true, 'status_column_id' => $status->id, 'done_label_ids' => ['done']]],
    ]);

    $response->assertOk();
    expect($date->fresh()->dateDeadline())->toBe(['enabled' => true, 'status_column_id' => $status->id, 'people_column_id' => null, 'done_label_ids' => ['done']]);
});

test('a Date column deadline can name an owner People column of the same table', function () {
    $user = User::factory()->create();
    [$board, $view, $status, $date] = createDeadlineTestBoard();
    $people = BoardColumn::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'type' => BoardColumn::TYPE_PEOPLE]);

    $this->actingAs($user, 'api')
        ->patchJson("/api/boards/{$board->id}/columns/{$date->id}", [
            'config' => ['deadline' => ['enabled' => true, 'status_column_id' => $status->id, 'people_column_id' => $people->id, 'done_label_ids' => []]],
        ])
        ->assertOk();

    expect($date->fresh()->dateDeadline()['people_column_id'])->toBe($people->id);
});

test('deadline mode drops an owner column that is not a People column of the same table', function () {
    $user = User::factory()->create();
    [$board, , $status, $date] = createDeadlineTestBoard();

    $this->actingAs($user, 'api')
        ->patchJson("/api/boards/{$board->id}/columns/{$date->id}", [
            'config' => ['deadline' => ['enabled' => true, 'status_column_id' => $status->id, 'people_column_id' => $status->id, 'done_label_ids' => []]],
        ])
        ->assertOk();

    expect($date->fresh()->dateDeadline()['people_column_id'])->toBeNull();
});

test('deadline mode is off on a Date column saved before the setting existed', function () {
    [, , , $date] = createDeadlineTestBoard();

    expect($date->dateDeadline())->toBe(['enabled' => false, 'status_column_id' => null, 'people_column_id' => null, 'done_label_ids' => []]);
});

test('deadline mode drops a Status column from another board', function () {
    $user = User::factory()->create();
    [$board, , , $date] = createDeadlineTestBoard();
    [, , $other_status] = createDeadlineTestBoard();

    $this->actingAs($user, 'api')
        ->patchJson("/api/boards/{$board->id}/columns/{$date->id}", [
            'config' => ['deadline' => ['enabled' => true, 'status_column_id' => $other_status->id, 'done_label_ids' => []]],
        ])
        ->assertOk();

    expect($date->fresh()->dateDeadline()['status_column_id'])->toBeNull();
});

test('a deleted Status column never fails a later settings save', function () {
    $user = User::factory()->create();
    [$board, , $status, $date] = createDeadlineTestBoard();
    $date->update(['config' => ['deadline' => ['enabled' => true, 'status_column_id' => $status->id, 'done_label_ids' => ['done']]]]);
    $status->delete();

    $this->actingAs($user, 'api')
        ->patchJson("/api/boards/{$board->id}/columns/{$date->id}", [
            'config' => [...$date->fresh()->config, 'hide_summary' => true],
        ])
        ->assertOk();

    expect($date->fresh()->dateDeadline())->toBe(['enabled' => true, 'status_column_id' => null, 'people_column_id' => null, 'done_label_ids' => ['done']]);
});

test('a duplicated tab points its deadline at its own Status column copy', function () {
    [$board, $view, $status, $date] = createDeadlineTestBoard();
    $people = BoardColumn::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'type' => BoardColumn::TYPE_PEOPLE]);
    $date->update(['config' => ['deadline' => ['enabled' => true, 'status_column_id' => $status->id, 'people_column_id' => $people->id, 'done_label_ids' => ['done']]]]);

    $copy = app(BoardDuplicationService::class)->duplicateView($view->fresh(), $board);

    $status_copy = $copy->columns()->where('type', BoardColumn::TYPE_STATUS)->firstOrFail();
    $date_copy = $copy->columns()->where('type', BoardColumn::TYPE_DATE)->firstOrFail();
    $people_copy = $copy->columns()->where('type', BoardColumn::TYPE_PEOPLE)->firstOrFail();
    expect($date_copy->dateDeadline()['status_column_id'])->toBe($status_copy->id)
        ->and($status_copy->id)->not->toBe($status->id)
        ->and($date_copy->dateDeadline()['people_column_id'])->toBe($people_copy->id);
});
