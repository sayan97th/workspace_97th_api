<?php

use App\Events\BoardAutomationsRan;
use App\Jobs\Automations\ContinueDelayedAutomationRunJob;
use App\Models\BoardAutomation;
use App\Models\BoardAutomationDelayedRun;
use App\Models\BoardAutomationRunLog;
use App\Models\BoardAutomationSetting;
use App\Models\BoardColumn;
use App\Models\BoardGroup;
use App\Models\BoardItem;
use App\Models\BoardItemValue;
use App\Models\BoardView;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use App\Services\Board\BoardAutomationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/*
 * "When Status changes to something, wait a few seconds, move the item to a group": the item
 * stays put while the wait runs, moves only when its status still matches, and a newer status
 * change cancels the pending move right away.
 */

/**
 * @return array{board: WorkspaceNavigationItem, view: BoardView, status: BoardColumn, groups: array<string, BoardGroup>}
 */
function statusMoveBoard(): array
{
    $workspace = Workspace::factory()->create();
    $board = WorkspaceNavigationItem::factory()->create(['workspace_id' => $workspace->id, 'type' => WorkspaceNavigationItem::TYPE_LEAF, 'parent_id' => null]);
    $view = BoardView::factory()->create(['board_id' => $board->id, 'is_primary' => true]);
    $groups = [];
    foreach (['Backlog', 'In Progress', 'Review', 'Completed'] as $position => $name) {
        $groups[$name] = BoardGroup::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'name' => $name, 'position' => $position]);
    }
    $status = BoardColumn::factory()->create([
        'board_id' => $board->id, 'board_view_id' => $view->id, 'type' => BoardColumn::TYPE_STATUS, 'label' => 'Status', 'scope' => BoardColumn::SCOPE_ITEM,
        'config' => ['options' => [
            ['id' => 'working', 'label' => 'Working on it', 'color' => '#fdab3d'],
            ['id' => 'review', 'label' => 'Ready for Review', 'color' => '#579bfc'],
            ['id' => 'done', 'label' => 'Done', 'color' => '#00c875'],
        ]],
    ]);

    return ['board' => $board, 'view' => $view, 'status' => $status, 'groups' => $groups];
}

/**
 * @param  array{board: WorkspaceNavigationItem, view: BoardView, status: BoardColumn, groups: array<string, BoardGroup>}  $setup
 */
function statusMoveRule(array $setup, string $status_value, string $group_name, int $seconds = 3): BoardAutomation
{
    $actions = [
        ['type' => 'wait', 'params' => ['amount' => $seconds, 'unit' => 'seconds', 'recheck_trigger' => true]],
        ['type' => 'move_to_group', 'params' => ['target_group_id' => $setup['groups'][$group_name]->id]],
    ];

    return BoardAutomation::create([
        'board_id' => $setup['board']->id,
        'board_view_id' => $setup['view']->id,
        'is_enabled' => true,
        'trigger_type' => BoardAutomation::TRIGGER_STATUS_CHANGED,
        'trigger_column_id' => $setup['status']->id,
        'trigger_value' => $status_value,
        'action_type' => $actions[0]['type'],
        'action_params' => $actions[0]['params'],
        'actions' => $actions,
    ]);
}

function statusMoveSet(User $actor, WorkspaceNavigationItem $board, BoardItem $item, BoardColumn $column, mixed $value): TestResponse
{
    return test()->actingAs($actor, 'api')->patchJson("/api/boards/{$board->id}/items/{$item->id}/values", [
        'values' => [(string) $column->id => $value],
    ])->assertOk();
}

function statusMoveContinueDue(): void
{
    $service = app(BoardAutomationService::class);
    BoardAutomationDelayedRun::where('status', BoardAutomationDelayedRun::STATUS_PENDING)->pluck('id')
        ->each(fn (int $id) => $service->continueDelayedRunById($id));
}

beforeEach(function () {
    Queue::fake([ContinueDelayedAutomationRunJob::class]);
    Carbon::setTestNow('2026-12-08 10:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

test('a status change moves the item to its group only once the wait is over, keeping the same item', function () {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    statusMoveRule($setup, 'done', 'Completed');
    $item = $setup['board']->items()->create(['group_id' => $setup['groups']['Review']->id, 'name' => 'Launch page', 'position' => 0]);
    $subitem = $setup['board']->items()->create(['group_id' => $setup['groups']['Review']->id, 'parent_id' => $item->id, 'name' => 'Copy', 'position' => 0]);

    $response = statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'done');

    $response->assertJsonPath('automation_effects.scheduled.0.item_id', $item->id)
        ->assertJsonPath('automation_effects.scheduled.0.action_type', 'move_to_group')
        ->assertJsonPath('automation_effects.scheduled.0.target_group_name', 'Completed')
        ->assertJsonPath('automation_effects.scheduled.0.run_at', Carbon::now()->addSeconds(3)->toIso8601String());
    expect($item->fresh()->group_id)->toBe($setup['groups']['Review']->id);
    Queue::assertPushed(ContinueDelayedAutomationRunJob::class, 1);

    // Not due yet: the queued job does nothing.
    $delayed = BoardAutomationDelayedRun::sole();
    expect(app(BoardAutomationService::class)->continueDelayedRunById($delayed->id))->toBeFalse();

    Carbon::setTestNow(Carbon::now()->addSeconds(3));
    expect(app(BoardAutomationService::class)->continueDelayedRunById($delayed->id))->toBeTrue();
    // Claimed once: the scheduler tick that follows finds nothing left to do.
    expect(app(BoardAutomationService::class)->runDelayedRuns())->toBe(0);

    $moved = BoardItem::find($item->id);
    expect($moved->group_id)->toBe($setup['groups']['Completed']->id)
        ->and($moved->name)->toBe('Launch page')
        ->and($subitem->fresh()->group_id)->toBe($setup['groups']['Completed']->id)
        ->and(BoardItemValue::where('item_id', $item->id)->where('column_id', $setup['status']->id)->value('value'))->toBe('done')
        ->and(BoardItem::count())->toBe(2);
});

test('changing the status again before the wait is over cancels the pending move and moves it back instead', function () {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    $done_rule = statusMoveRule($setup, 'done', 'Completed');
    statusMoveRule($setup, 'working', 'In Progress');
    $item = $setup['board']->items()->create(['group_id' => $setup['groups']['Review']->id, 'name' => 'Reopened task', 'position' => 0]);

    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'done');
    $done_run = BoardAutomationDelayedRun::where('automation_id', $done_rule->id)->sole();

    Carbon::setTestNow(Carbon::now()->addSecond());
    $effects = statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'working')->json('automation_effects');
    expect(collect($effects['cancelled'])->pluck('delayed_run_id')->all())->toContain($done_run->id);
    expect(collect($effects['scheduled'])->pluck('target_group_name')->all())->toContain('In Progress');

    expect($done_run->fresh()->status)->toBe(BoardAutomationDelayedRun::STATUS_CANCELLED);
    expect(BoardAutomationRunLog::where('automation_id', $done_rule->id)->where('status', 'skipped')->value('message'))
        ->toBe('"Status" changed again before the wait was over.');

    Carbon::setTestNow(Carbon::now()->addSeconds(5));
    statusMoveContinueDue();

    expect($item->fresh()->group_id)->toBe($setup['groups']['In Progress']->id);
});

test('a waiting move is dropped when the status no longer matches, even if the change bypassed the triggers', function () {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    statusMoveRule($setup, 'done', 'Completed');
    $item = $setup['board']->items()->create(['group_id' => $setup['groups']['Review']->id, 'name' => 'Imported task', 'position' => 0]);

    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'done');
    BoardItemValue::where('item_id', $item->id)->where('column_id', $setup['status']->id)->update(['value' => json_encode('review')]);

    Carbon::setTestNow(Carbon::now()->addSeconds(3));
    statusMoveContinueDue();

    expect($item->fresh()->group_id)->toBe($setup['groups']['Review']->id);
    expect(BoardAutomationDelayedRun::sole()->status)->toBe(BoardAutomationDelayedRun::STATUS_CANCELLED);
});

test('a waiting move is skipped when the destination group was deleted', function () {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    statusMoveRule($setup, 'done', 'Completed');
    $item = $setup['board']->items()->create(['group_id' => $setup['groups']['Review']->id, 'name' => 'Orphan', 'position' => 0]);

    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'done');
    $setup['groups']['Completed']->delete();

    Carbon::setTestNow(Carbon::now()->addSeconds(3));
    statusMoveContinueDue();

    expect($item->fresh()->group_id)->toBe($setup['groups']['Review']->id);
    expect(BoardAutomationRunLog::where('action_type', 'move_to_group')->value('message'))->toBe('The target group no longer exists.');
});

test('a turned off rule never moves the item, and every status rule moves to its own group', function () {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    $done_rule = statusMoveRule($setup, 'done', 'Completed');
    statusMoveRule($setup, 'review', 'Review');
    $first = $setup['board']->items()->create(['group_id' => $setup['groups']['Backlog']->id, 'name' => 'First', 'position' => 0]);
    $second = $setup['board']->items()->create(['group_id' => $setup['groups']['Backlog']->id, 'name' => 'Second', 'position' => 1]);

    statusMoveSet($actor, $setup['board'], $first, $setup['status'], 'review');
    statusMoveSet($actor, $setup['board'], $second, $setup['status'], 'done');
    $done_rule->update(['is_enabled' => false]);

    Carbon::setTestNow(Carbon::now()->addSeconds(3));
    statusMoveContinueDue();

    expect($first->fresh()->group_id)->toBe($setup['groups']['Review']->id);
    expect($second->fresh()->group_id)->toBe($setup['groups']['Backlog']->id);
});

test('a wait in seconds is limited to one minute', function () {
    $setup = statusMoveBoard();
    $user = User::factory()->create();
    $payload = fn (int $seconds) => [
        'view_id' => $setup['view']->id,
        'trigger_type' => 'status_changed',
        'trigger_column_id' => $setup['status']->id,
        'trigger_value' => 'done',
        'actions' => [
            ['type' => 'wait', 'params' => ['amount' => $seconds, 'unit' => 'seconds', 'recheck_trigger' => true]],
            ['type' => 'move_to_group', 'params' => ['target_group_id' => $setup['groups']['Completed']->id]],
        ],
    ];

    $this->actingAs($user, 'api')->postJson("/api/boards/{$setup['board']->id}/automations", $payload(61))
        ->assertStatus(422)->assertJsonValidationErrors(['actions.0.params.amount']);

    $this->actingAs($user, 'api')->postJson("/api/boards/{$setup['board']->id}/automations", $payload(3))->assertCreated();
    expect(BoardAutomation::sole()->resolvedActions()[0]['params'])->toMatchArray(['amount' => 3, 'unit' => 'seconds', 'recheck_trigger' => true]);
});

test('the move broadcast from the queue is marked detached, so the board applies it at once', function () {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    statusMoveRule($setup, 'done', 'Completed');
    $item = $setup['board']->items()->create(['group_id' => $setup['groups']['Review']->id, 'name' => 'Live move', 'position' => 0]);

    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'done');
    Event::fake([BoardAutomationsRan::class]);

    Carbon::setTestNow(Carbon::now()->addSeconds(3));
    (new ContinueDelayedAutomationRunJob(BoardAutomationDelayedRun::sole()->id))->handle(app(BoardAutomationService::class));

    Event::assertDispatched(BoardAutomationsRan::class, fn (BoardAutomationsRan $event) => $event->is_detached
        && $event->actor_id === $actor->id
        && in_array($item->id, $event->item_ids, true)
        && collect($event->runs)->contains('action_type', 'move_to_group'));
});

// ── Timing and the queue ─────────────────────────────────────────────────────

test('the wait history line says the item waits, and the move is logged once it lands', function () {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    $rule = statusMoveRule($setup, 'done', 'Completed', 5);
    $item = $setup['board']->items()->create(['group_id' => $setup['groups']['Backlog']->id, 'name' => 'Logged', 'position' => 0]);

    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'done')
        ->assertJsonPath('automation_effects.scheduled.0.run_at', Carbon::now()->addSeconds(5)->toIso8601String())
        ->assertJsonPath('automation_effects.scheduled.0.target_group_color', $setup['groups']['Completed']->accent_color);

    $logs = fn () => BoardAutomationRunLog::where('automation_id', $rule->id)->orderBy('id')->get(['action_type', 'status', 'message']);
    expect($logs()->toArray())->toBe([['action_type' => 'wait', 'status' => 'success', 'message' => 'Waiting 5 seconds, then the next actions run.']]);

    Carbon::setTestNow(Carbon::now()->addSeconds(4));
    statusMoveContinueDue();
    expect($item->fresh()->group_id)->toBe($setup['groups']['Backlog']->id);

    Carbon::setTestNow(Carbon::now()->addSecond());
    statusMoveContinueDue();
    expect($logs()->last()->toArray())->toBe(['action_type' => 'move_to_group', 'status' => 'success', 'message' => 'Moved the item to "Completed".']);
});

test('the scheduler still moves the item when the queued job never ran', function () {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    statusMoveRule($setup, 'done', 'Completed');
    $item = $setup['board']->items()->create(['group_id' => $setup['groups']['Backlog']->id, 'name' => 'Queue down', 'position' => 0]);

    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'done');
    Carbon::setTestNow(Carbon::now()->addMinute());

    expect(app(BoardAutomationService::class)->runDelayedRuns())->toBe(1);
    expect($item->fresh()->group_id)->toBe($setup['groups']['Completed']->id);
    // The late job finds the run already claimed.
    expect(app(BoardAutomationService::class)->continueDelayedRunById(BoardAutomationDelayedRun::sole()->id))->toBeFalse();
});

test('the queued job continues a due run and ignores a cancelled one', function () {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    statusMoveRule($setup, 'done', 'Completed');
    statusMoveRule($setup, 'working', 'In Progress');
    $item = $setup['board']->items()->create(['group_id' => $setup['groups']['Backlog']->id, 'name' => 'Job', 'position' => 0]);

    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'done');
    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'working');
    [$cancelled, $pending] = BoardAutomationDelayedRun::orderBy('id')->get()->all();

    Carbon::setTestNow(Carbon::now()->addSeconds(3));
    (new ContinueDelayedAutomationRunJob($cancelled->id))->handle(app(BoardAutomationService::class));
    expect($item->fresh()->group_id)->toBe($setup['groups']['Backlog']->id);

    (new ContinueDelayedAutomationRunJob($pending->id))->handle(app(BoardAutomationService::class));
    expect($item->fresh()->group_id)->toBe($setup['groups']['In Progress']->id);
});

test('only waits of fifteen minutes or less are queued, and only waits in seconds show on the row', function () {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    $item = $setup['board']->items()->create(['group_id' => $setup['groups']['Backlog']->id, 'name' => 'Long waits', 'position' => 0]);
    $rule = fn (string $value, int $amount, string $unit) => BoardAutomation::create([
        'board_id' => $setup['board']->id, 'board_view_id' => $setup['view']->id, 'is_enabled' => true,
        'trigger_type' => BoardAutomation::TRIGGER_STATUS_CHANGED, 'trigger_column_id' => $setup['status']->id, 'trigger_value' => $value,
        'action_type' => 'wait', 'action_params' => ['amount' => $amount, 'unit' => $unit],
        'actions' => [
            ['type' => 'wait', 'params' => ['amount' => $amount, 'unit' => $unit, 'recheck_trigger' => true]],
            ['type' => 'move_to_group', 'params' => ['target_group_id' => $setup['groups']['Completed']->id]],
        ],
    ]);
    $rule('working', 10, 'minutes');
    $rule('done', 2, 'hours');

    $effects = statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'working')->json('automation_effects');
    expect($effects['scheduled'] ?? [])->toBe([]);
    Queue::assertPushed(ContinueDelayedAutomationRunJob::class, 1);

    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'done');
    Queue::assertPushed(ContinueDelayedAutomationRunJob::class, 1);
    expect(BoardAutomationDelayedRun::where('status', 'pending')->sole()->run_at->toDateTimeString())->toBe('2026-12-08 12:00:00');
});

test('a paused board keeps the move waiting until it is resumed', function () {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    statusMoveRule($setup, 'done', 'Completed');
    $item = $setup['board']->items()->create(['group_id' => $setup['groups']['Backlog']->id, 'name' => 'Paused', 'position' => 0]);

    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'done');
    $setting = BoardAutomationSetting::create(['board_id' => $setup['board']->id, 'paused_at' => now()]);

    Carbon::setTestNow(Carbon::now()->addSeconds(3));
    statusMoveContinueDue();
    expect($item->fresh()->group_id)->toBe($setup['groups']['Backlog']->id);
    expect(BoardAutomationDelayedRun::sole()->status)->toBe(BoardAutomationDelayedRun::STATUS_PENDING);

    $setting->update(['paused_at' => null]);
    expect(app(BoardAutomationService::class)->runDelayedRuns())->toBe(1);
    expect($item->fresh()->group_id)->toBe($setup['groups']['Completed']->id);
});

// ── Revalidation and cancellation ────────────────────────────────────────────

test('clearing the status cancels the pending move', function () {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    statusMoveRule($setup, 'done', 'Completed');
    $item = $setup['board']->items()->create(['group_id' => $setup['groups']['Backlog']->id, 'name' => 'Cleared', 'position' => 0]);

    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'done');
    statusMoveSet($actor, $setup['board'], $item, $setup['status'], null);

    expect(BoardAutomationDelayedRun::sole()->status)->toBe(BoardAutomationDelayedRun::STATUS_CANCELLED);
    Carbon::setTestNow(Carbon::now()->addSeconds(3));
    statusMoveContinueDue();
    expect($item->fresh()->group_id)->toBe($setup['groups']['Backlog']->id);
});

test('a change on one item never cancels the move of another item', function () {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    statusMoveRule($setup, 'done', 'Completed');
    $first = $setup['board']->items()->create(['group_id' => $setup['groups']['Backlog']->id, 'name' => 'First', 'position' => 0]);
    $second = $setup['board']->items()->create(['group_id' => $setup['groups']['Backlog']->id, 'name' => 'Second', 'position' => 1]);

    statusMoveSet($actor, $setup['board'], $first, $setup['status'], 'done');
    statusMoveSet($actor, $setup['board'], $second, $setup['status'], 'done');
    statusMoveSet($actor, $setup['board'], $second, $setup['status'], 'working');

    Carbon::setTestNow(Carbon::now()->addSeconds(3));
    statusMoveContinueDue();

    expect($first->fresh()->group_id)->toBe($setup['groups']['Completed']->id);
    expect($second->fresh()->group_id)->toBe($setup['groups']['Backlog']->id);
});

test('another column changing never cancels the pending move', function () {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    statusMoveRule($setup, 'done', 'Completed');
    $notes = BoardColumn::factory()->create(['board_id' => $setup['board']->id, 'board_view_id' => $setup['view']->id, 'type' => BoardColumn::TYPE_TEXT, 'label' => 'Notes', 'scope' => BoardColumn::SCOPE_ITEM]);
    $item = $setup['board']->items()->create(['group_id' => $setup['groups']['Backlog']->id, 'name' => 'Noted', 'position' => 0]);

    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'done');
    statusMoveSet($actor, $setup['board'], $item, $notes, 'Ready to ship');

    Carbon::setTestNow(Carbon::now()->addSeconds(3));
    statusMoveContinueDue();
    expect($item->fresh()->group_id)->toBe($setup['groups']['Completed']->id);
    expect(BoardItemValue::where('item_id', $item->id)->where('column_id', $notes->id)->value('value'))->toBe('Ready to ship');
});

test('"Always continue" moves the item even when the status changed again', function () {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    $rule = statusMoveRule($setup, 'done', 'Completed');
    $rule->update(['actions' => [
        ['type' => 'wait', 'params' => ['amount' => 3, 'unit' => 'seconds', 'recheck_trigger' => false]],
        ['type' => 'move_to_group', 'params' => ['target_group_id' => $setup['groups']['Completed']->id]],
    ]]);
    $item = $setup['board']->items()->create(['group_id' => $setup['groups']['Backlog']->id, 'name' => 'Always', 'position' => 0]);

    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'done');
    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'working');
    expect(BoardAutomationDelayedRun::sole()->status)->toBe(BoardAutomationDelayedRun::STATUS_PENDING);

    Carbon::setTestNow(Carbon::now()->addSeconds(3));
    statusMoveContinueDue();
    expect($item->fresh()->group_id)->toBe($setup['groups']['Completed']->id);
});

test('a status rule for any value only moves while the status has not changed', function () {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    $rule = statusMoveRule($setup, 'done', 'Review');
    $rule->update(['trigger_value' => null]);
    $item = $setup['board']->items()->create(['group_id' => $setup['groups']['Backlog']->id, 'name' => 'Any value', 'position' => 0]);

    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'working');
    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'review');
    expect(BoardAutomationDelayedRun::orderBy('id')->pluck('status')->all())->toBe(['cancelled', 'pending']);

    Carbon::setTestNow(Carbon::now()->addSeconds(3));
    statusMoveContinueDue();
    expect($item->fresh()->group_id)->toBe($setup['groups']['Review']->id);
});

test('the conditions are checked again after the wait when asked to', function () {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    $priority = BoardColumn::factory()->create(['board_id' => $setup['board']->id, 'board_view_id' => $setup['view']->id, 'type' => BoardColumn::TYPE_TEXT, 'label' => 'Owner note', 'scope' => BoardColumn::SCOPE_ITEM]);
    $rule = statusMoveRule($setup, 'done', 'Completed');
    $rule->update([
        'conditions' => [['column_id' => (string) $priority->id, 'condition' => 'is_empty', 'value' => '', 'values' => []]],
        'actions' => [
            ['type' => 'wait', 'params' => ['amount' => 3, 'unit' => 'seconds', 'recheck_trigger' => true, 'recheck_conditions' => true]],
            ['type' => 'move_to_group', 'params' => ['target_group_id' => $setup['groups']['Completed']->id]],
        ],
    ]);
    $item = $setup['board']->items()->create(['group_id' => $setup['groups']['Backlog']->id, 'name' => 'Conditional', 'position' => 0]);

    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'done');
    statusMoveSet($actor, $setup['board'], $item, $priority, 'Hold it here');

    Carbon::setTestNow(Carbon::now()->addSeconds(3));
    statusMoveContinueDue();
    expect($item->fresh()->group_id)->toBe($setup['groups']['Backlog']->id);
    expect(BoardAutomationDelayedRun::sole()->status)->toBe(BoardAutomationDelayedRun::STATUS_CANCELLED);
});

test('an item archived or deleted while waiting is never moved', function (string $how) {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    statusMoveRule($setup, 'done', 'Completed');
    $item = $setup['board']->items()->create(['group_id' => $setup['groups']['Backlog']->id, 'name' => 'Gone', 'position' => 0]);

    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'done');
    $how === 'archived' ? $item->update(['is_archived' => true]) : $item->delete();

    Carbon::setTestNow(Carbon::now()->addSeconds(3));
    statusMoveContinueDue();

    expect(BoardAutomationDelayedRun::sole()->status)->toBe(BoardAutomationDelayedRun::STATUS_CANCELLED);
    expect(BoardItem::withTrashed()->find($item->id)->group_id)->toBe($setup['groups']['Backlog']->id);
})->with(['archived', 'deleted']);

test('a deleted rule takes its waiting runs with it', function () {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    $rule = statusMoveRule($setup, 'done', 'Completed');
    $item = $setup['board']->items()->create(['group_id' => $setup['groups']['Backlog']->id, 'name' => 'Rule gone', 'position' => 0]);

    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'done');
    $delayed_id = BoardAutomationDelayedRun::sole()->id;
    $rule->delete();

    Carbon::setTestNow(Carbon::now()->addSeconds(3));
    expect(app(BoardAutomationService::class)->continueDelayedRunById($delayed_id))->toBeFalse();
    expect($item->fresh()->group_id)->toBe($setup['groups']['Backlog']->id);
});

test('an item already moved by hand to the group is left where it is', function () {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    $rule = statusMoveRule($setup, 'done', 'Completed');
    $item = $setup['board']->items()->create(['group_id' => $setup['groups']['Backlog']->id, 'name' => 'Manual', 'position' => 0]);

    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'done');
    $item->update(['group_id' => $setup['groups']['Completed']->id, 'position' => 0]);

    Carbon::setTestNow(Carbon::now()->addSeconds(3));
    statusMoveContinueDue();

    expect($item->fresh()->position)->toBe(0);
    expect(BoardAutomationRunLog::where('automation_id', $rule->id)->where('action_type', 'move_to_group')->value('message'))->toBe('The item was already in the target group.');
});

// ── Where the item lands ─────────────────────────────────────────────────────

test('the moved item goes below the items already in the group', function () {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    statusMoveRule($setup, 'done', 'Completed');
    foreach (['Old one', 'Old two'] as $position => $name) {
        $setup['board']->items()->create(['group_id' => $setup['groups']['Completed']->id, 'name' => $name, 'position' => $position + 1]);
    }
    $item = $setup['board']->items()->create(['group_id' => $setup['groups']['Backlog']->id, 'name' => 'Newcomer', 'position' => 0]);

    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'done');
    Carbon::setTestNow(Carbon::now()->addSeconds(3));
    statusMoveContinueDue();

    expect($item->fresh()->position)->toBe(3);
});

test('an item moved back keeps every value it had', function () {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    statusMoveRule($setup, 'done', 'Completed');
    statusMoveRule($setup, 'working', 'In Progress');
    $notes = BoardColumn::factory()->create(['board_id' => $setup['board']->id, 'board_view_id' => $setup['view']->id, 'type' => BoardColumn::TYPE_TEXT, 'label' => 'Notes', 'scope' => BoardColumn::SCOPE_ITEM]);
    $item = $setup['board']->items()->create(['group_id' => $setup['groups']['Backlog']->id, 'name' => 'Round trip', 'position' => 0]);
    statusMoveSet($actor, $setup['board'], $item, $notes, 'Keep me');

    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'done');
    Carbon::setTestNow(Carbon::now()->addSeconds(3));
    statusMoveContinueDue();
    expect($item->fresh()->group_id)->toBe($setup['groups']['Completed']->id);

    statusMoveSet($actor, $setup['board'], $item, $setup['status'], 'working');
    Carbon::setTestNow(Carbon::now()->addSeconds(3));
    statusMoveContinueDue();

    expect($item->fresh()->group_id)->toBe($setup['groups']['In Progress']->id);
    expect(BoardItemValue::where('item_id', $item->id)->where('column_id', $notes->id)->value('value'))->toBe('Keep me');
    expect(BoardItem::where('name', 'Round trip')->count())->toBe(1);
});

// ── Test runs and validation ─────────────────────────────────────────────────

test('a test run says it would wait and stores nothing', function () {
    $setup = statusMoveBoard();
    $actor = User::factory()->create();
    $rule = statusMoveRule($setup, 'done', 'Completed');
    $item = $setup['board']->items()->create(['group_id' => $setup['groups']['Backlog']->id, 'name' => 'Dry', 'position' => 0]);

    $result = app(BoardAutomationService::class)->testRun($rule->fresh(['board', 'creator', 'owner']), $item, $actor);

    expect(json_encode($result))->toContain('Would wait 3 seconds');
    expect(BoardAutomationDelayedRun::count())->toBe(0);
    expect($item->fresh()->group_id)->toBe($setup['groups']['Backlog']->id);
    Queue::assertNothingPushed();
});

test('the builder rejects broken wait steps', function (array $params, string $error) {
    $setup = statusMoveBoard();
    $user = User::factory()->create();

    $this->actingAs($user, 'api')->postJson("/api/boards/{$setup['board']->id}/automations", [
        'view_id' => $setup['view']->id,
        'trigger_type' => 'status_changed',
        'trigger_column_id' => $setup['status']->id,
        'trigger_value' => 'done',
        'actions' => [
            ['type' => 'wait', 'params' => $params],
            ['type' => 'move_to_group', 'params' => ['target_group_id' => $setup['groups']['Completed']->id]],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors([$error]);
})->with([
    'zero seconds' => [['amount' => 0, 'unit' => 'seconds'], 'actions.0.params.amount'],
    'unknown unit' => [['amount' => 3, 'unit' => 'weeks'], 'actions.0.params.unit'],
    'recheck not a flag' => [['amount' => 3, 'unit' => 'seconds', 'recheck_trigger' => 'maybe'], 'actions.0.params.recheck_trigger'],
]);

test('the builder accepts a wait of exactly one minute in seconds', function () {
    $setup = statusMoveBoard();
    $user = User::factory()->create();

    $this->actingAs($user, 'api')->postJson("/api/boards/{$setup['board']->id}/automations", [
        'view_id' => $setup['view']->id,
        'trigger_type' => 'status_changed',
        'trigger_column_id' => $setup['status']->id,
        'trigger_value' => 'done',
        'actions' => [
            ['type' => 'wait', 'params' => ['amount' => 60, 'unit' => 'seconds', 'recheck_trigger' => true]],
            ['type' => 'move_to_group', 'params' => ['target_group_id' => $setup['groups']['Completed']->id]],
        ],
    ])->assertCreated();
});
