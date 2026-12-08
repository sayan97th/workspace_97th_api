<?php

use App\Models\BoardColumn;
use App\Models\BoardItem;
use App\Models\BoardItemValue;
use App\Models\BoardView;
use App\Models\Notification;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use App\Services\Board\DueDateReminderService;
use Illuminate\Support\Carbon;

/**
 * A board with a Status, two People columns and an item, plus a due column of `$type` that sends
 * reminders the day before.
 *
 * @return array{item: BoardItem, due: BoardColumn, status: BoardColumn, owner: BoardColumn, reviewer: BoardColumn}
 */
function createReminderBoard(string $type): array
{
    $workspace = Workspace::factory()->create();
    $board = WorkspaceNavigationItem::factory()->create(['workspace_id' => $workspace->id, 'type' => WorkspaceNavigationItem::TYPE_LEAF, 'parent_id' => null]);
    $view = BoardView::factory()->create(['board_id' => $board->id, 'is_primary' => true, 'label' => 'Main table']);
    $column = fn (string $column_type, array $config = []) => BoardColumn::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'type' => $column_type, 'config' => $config ?: null]);

    $status = $column(BoardColumn::TYPE_STATUS);
    $owner = $column(BoardColumn::TYPE_PEOPLE);
    $reviewer = $column(BoardColumn::TYPE_PEOPLE);
    $due = $column($type, ['reminder' => ['enabled' => true, 'days_before' => 1]]);
    $item = BoardItem::factory()->create(['board_id' => $board->id]);

    return compact('item', 'due', 'status', 'owner', 'reviewer');
}

function setReminderValue(BoardItem $item, BoardColumn $column, mixed $value): void
{
    BoardItemValue::create(['item_id' => $item->id, 'column_id' => $column->id, 'value' => $value]);
}

function dueDateReminderCount(User $user): int
{
    return Notification::where('user_id', $user->id)->where('type', Notification::TYPE_DUE_DATE_REMINDER)->count();
}

beforeEach(fn () => Carbon::setTestNow('2026-12-08 08:00:00'));
afterEach(fn () => Carbon::setTestNow());

test('a Timeline column reminds on its end date', function () {
    $user = User::factory()->create();
    ['item' => $item, 'due' => $due, 'owner' => $owner] = createReminderBoard(BoardColumn::TYPE_TIMELINE);
    setReminderValue($item, $due, ['start' => '2026-12-01', 'end' => '2026-12-09']);
    setReminderValue($item, $owner, [$user->id]);

    app(DueDateReminderService::class)->run();

    expect(dueDateReminderCount($user))->toBe(1);
});

test('a Date with a time still reminds on its day', function () {
    $user = User::factory()->create();
    ['item' => $item, 'due' => $due, 'owner' => $owner] = createReminderBoard(BoardColumn::TYPE_DATE);
    setReminderValue($item, $due, '2026-12-09T17:00');
    setReminderValue($item, $owner, [$user->id]);

    app(DueDateReminderService::class)->run();

    expect(dueDateReminderCount($user))->toBe(1);
});

test('deadline mode skips done items and only notifies its owner column', function () {
    $owner_user = User::factory()->create();
    $reviewer_user = User::factory()->create();
    ['item' => $item, 'due' => $due, 'status' => $status, 'owner' => $owner, 'reviewer' => $reviewer] = createReminderBoard(BoardColumn::TYPE_DATE);
    $due->update(['config' => [...$due->config, 'deadline' => ['enabled' => true, 'status_column_id' => $status->id, 'people_column_id' => $owner->id, 'done_label_ids' => ['done']]]]);
    setReminderValue($item, $due, '2026-12-09');
    setReminderValue($item, $owner, [$owner_user->id]);
    setReminderValue($item, $reviewer, [$reviewer_user->id]);

    app(DueDateReminderService::class)->run();

    expect(dueDateReminderCount($owner_user))->toBe(1)
        ->and(dueDateReminderCount($reviewer_user))->toBe(0);

    // A done item gets no reminder.
    $done_item = BoardItem::factory()->create(['board_id' => $item->board_id]);
    setReminderValue($done_item, $due, '2026-12-09');
    setReminderValue($done_item, $owner, [$owner_user->id]);
    setReminderValue($done_item, $status, 'done');

    app(DueDateReminderService::class)->run();

    expect(dueDateReminderCount($owner_user))->toBe(1);
});

test('a Timeline column saves its deadline mode', function () {
    ['due' => $due, 'status' => $status] = createReminderBoard(BoardColumn::TYPE_TIMELINE);
    $due->update(['config' => ['deadline' => ['enabled' => true, 'status_column_id' => $status->id, 'done_label_ids' => ['done']]]]);

    expect($due->fresh()->dateDeadline()['enabled'])->toBeTrue();
});
