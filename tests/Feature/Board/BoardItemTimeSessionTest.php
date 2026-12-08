<?php

use App\Models\BoardColumn;
use App\Models\BoardGroup;
use App\Models\BoardItemTimeSession;
use App\Models\BoardItemValue;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use Illuminate\Support\Carbon;

/**
 * Time Tracking Log, like monday.com: every stretch of tracked time is its own session, people
 * can add, edit, delete and clear sessions, and the cell total always equals their sum.
 */
function createTimeTrackingBoard(): array
{
    $workspace = Workspace::factory()->create();
    $board = WorkspaceNavigationItem::factory()->create([
        'workspace_id' => $workspace->id,
        'type' => WorkspaceNavigationItem::TYPE_LEAF,
        'parent_id' => null,
    ]);
    $group = BoardGroup::factory()->create(['board_id' => $board->id]);
    $column = BoardColumn::factory()->create(['board_id' => $board->id, 'type' => BoardColumn::TYPE_TIME_TRACKING, 'label' => 'Time Tracking']);
    $board_item = $board->items()->create(['group_id' => $group->id, 'name' => 'Task 1', 'position' => 0]);

    return [$board, $column, $board_item];
}

function timeSessionsUrl(WorkspaceNavigationItem $board, $board_item, BoardColumn $column, string $suffix = ''): string
{
    return "/api/boards/{$board->id}/items/{$board_item->id}/time-tracking/{$column->id}/sessions{$suffix}";
}

function storedTimeValue($board_item, BoardColumn $column): mixed
{
    return BoardItemValue::where('item_id', $board_item->id)->where('column_id', $column->id)->first()?->value;
}

afterEach(fn () => Carbon::setTestNow());

test('stopping the timer records a session and the total equals the sessions', function () {
    [$board, $column, $board_item] = createTimeTrackingBoard();
    $user = User::factory()->create();

    Carbon::setTestNow('2026-12-08 09:00:00');
    $this->actingAs($user, 'api')
        ->patchJson("/api/boards/{$board->id}/items/{$board_item->id}/values", [
            'values' => [(string) $column->id => ['seconds' => 0, 'running_since' => '2020-01-01T00:00:00Z']],
        ])
        ->assertOk();

    // The server clock starts the timer, never the client's.
    expect(storedTimeValue($board_item, $column)['running_since'])->toStartWith('2026-12-08T09:00:00');

    Carbon::setTestNow('2026-12-08 09:30:00');
    $this->actingAs($user, 'api')
        ->patchJson("/api/boards/{$board->id}/items/{$board_item->id}/values", [
            // A wrong client total is ignored.
            'values' => [(string) $column->id => ['seconds' => 99999, 'running_since' => null]],
        ])
        ->assertOk();

    $session = BoardItemTimeSession::sole();
    expect($session->duration_seconds)->toBe(1800)
        ->and($session->user_id)->toBe($user->id)
        ->and($session->source)->toBe(BoardItemTimeSession::SOURCE_TIMER)
        ->and(storedTimeValue($board_item, $column))->toBe(['seconds' => 1800, 'running_since' => null]);
});

test('stopping twice does not count the same time twice', function () {
    [$board, $column, $board_item] = createTimeTrackingBoard();
    $user = User::factory()->create();
    $stop = ['values' => [(string) $column->id => ['seconds' => 0, 'running_since' => null, 'action' => 'stop']]];

    Carbon::setTestNow('2026-12-08 09:00:00');
    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/{$board_item->id}/values", [
        'values' => [(string) $column->id => ['seconds' => 0, 'running_since' => now()->toIso8601String(), 'action' => 'start']],
    ]);
    Carbon::setTestNow('2026-12-08 09:10:00');
    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/{$board_item->id}/values", $stop)->assertOk();
    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/{$board_item->id}/values", $stop)->assertOk();

    expect(BoardItemTimeSession::count())->toBe(1)
        ->and(storedTimeValue($board_item, $column)['seconds'])->toBe(600);
});

test('a session can be added manually and repeated submits do not duplicate it', function () {
    Carbon::setTestNow('2026-12-08 12:00:00');
    [$board, $column, $board_item] = createTimeTrackingBoard();
    $user = User::factory()->create();
    $payload = ['started_at' => '2026-12-08T09:00:00Z', 'ended_at' => '2026-12-08T10:30:00Z', 'client_request_id' => 'abc-123'];

    $this->actingAs($user, 'api')->postJson(timeSessionsUrl($board, $board_item, $column), $payload)
        ->assertCreated()
        ->assertJsonPath('value.seconds', 5400)
        ->assertJsonPath('sessions.0.duration_seconds', 5400)
        ->assertJsonPath('sessions.0.is_manual', true)
        ->assertJsonPath('sessions.0.user.id', $user->id);

    $this->actingAs($user, 'api')->postJson(timeSessionsUrl($board, $board_item, $column), $payload)->assertOk();

    expect(BoardItemTimeSession::count())->toBe(1)
        ->and(storedTimeValue($board_item, $column)['seconds'])->toBe(5400);
});

test('manual sessions are validated', function (array $payload, string $field) {
    Carbon::setTestNow('2026-12-08 12:00:00');
    [$board, $column, $board_item] = createTimeTrackingBoard();

    $this->actingAs(User::factory()->create(), 'api')
        ->postJson(timeSessionsUrl($board, $board_item, $column), $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(BoardItemTimeSession::count())->toBe(0);
})->with([
    'end before start' => [['started_at' => '2026-12-08T10:00:00Z', 'ended_at' => '2026-12-08T09:00:00Z'], 'ended_at'],
    'future session' => [['started_at' => '2026-12-08T13:00:00Z', 'ended_at' => '2026-12-08T14:00:00Z'], 'ended_at'],
    'longer than a day' => [['started_at' => '2026-12-06T09:00:00Z', 'ended_at' => '2026-12-07T10:00:00Z'], 'ended_at'],
]);

test('a manual session cannot overlap another session of the same person', function () {
    Carbon::setTestNow('2026-12-08 12:00:00');
    [$board, $column, $board_item] = createTimeTrackingBoard();
    $user = User::factory()->create();

    $this->actingAs($user, 'api')->postJson(timeSessionsUrl($board, $board_item, $column), [
        'started_at' => '2026-12-08T09:00:00Z', 'ended_at' => '2026-12-08T10:00:00Z',
    ])->assertCreated();

    $this->actingAs($user, 'api')->postJson(timeSessionsUrl($board, $board_item, $column), [
        'started_at' => '2026-12-08T09:30:00Z', 'ended_at' => '2026-12-08T10:30:00Z',
    ])->assertUnprocessable()->assertJsonValidationErrors('started_at');
});

test('editing a session recalculates its duration and the total and marks it as edited', function () {
    Carbon::setTestNow('2026-12-08 12:00:00');
    [$board, $column, $board_item] = createTimeTrackingBoard();
    $user = User::factory()->create();

    $this->actingAs($user, 'api')->postJson(timeSessionsUrl($board, $board_item, $column), [
        'started_at' => '2026-12-08T08:00:00Z', 'ended_at' => '2026-12-08T09:00:00Z',
    ]);
    $first = BoardItemTimeSession::sole();
    $first->update(['source' => BoardItemTimeSession::SOURCE_TIMER]);

    $this->actingAs($user, 'api')
        ->patchJson(timeSessionsUrl($board, $board_item, $column, "/{$first->id}"), [
            'started_at' => '2026-12-08T08:00:00Z', 'ended_at' => '2026-12-08T08:15:00Z',
        ])
        ->assertOk()
        ->assertJsonPath('value.seconds', 900)
        ->assertJsonPath('sessions.0.duration_seconds', 900)
        ->assertJsonPath('sessions.0.is_manual', true);

    expect($first->fresh()->edited_at)->not->toBeNull()
        ->and($first->fresh()->edited_by_id)->toBe($user->id);
});

test('deleting a session keeps the others and subtracts its time', function () {
    Carbon::setTestNow('2026-12-08 12:00:00');
    [$board, $column, $board_item] = createTimeTrackingBoard();
    $user = User::factory()->create();

    foreach ([['08:00', '09:00'], ['10:00', '10:30']] as [$from, $to]) {
        $this->actingAs($user, 'api')->postJson(timeSessionsUrl($board, $board_item, $column), [
            'started_at' => "2026-12-08T{$from}:00Z", 'ended_at' => "2026-12-08T{$to}:00Z",
        ])->assertCreated();
    }
    $hour = BoardItemTimeSession::where('duration_seconds', 3600)->sole();

    $this->actingAs($user, 'api')
        ->deleteJson(timeSessionsUrl($board, $board_item, $column, "/{$hour->id}"))
        ->assertOk()
        ->assertJsonCount(1, 'sessions')
        ->assertJsonPath('value.seconds', 1800);
});

test('clear removes every session and stops a running timer', function () {
    Carbon::setTestNow('2026-12-08 12:00:00');
    [$board, $column, $board_item] = createTimeTrackingBoard();
    $user = User::factory()->create();

    $this->actingAs($user, 'api')->postJson(timeSessionsUrl($board, $board_item, $column), [
        'started_at' => '2026-12-08T08:00:00Z', 'ended_at' => '2026-12-08T09:00:00Z',
    ]);
    $this->actingAs($user, 'api')->patchJson("/api/boards/{$board->id}/items/{$board_item->id}/values", [
        'values' => [(string) $column->id => ['seconds' => 3600, 'running_since' => now()->toIso8601String()]],
    ]);

    $this->actingAs($user, 'api')
        ->deleteJson(timeSessionsUrl($board, $board_item, $column))
        ->assertOk()
        ->assertJsonCount(0, 'sessions')
        ->assertJsonPath('value', ['seconds' => 0, 'running_since' => null]);
});

test('time tracked before the log existed shows up as one session', function () {
    [$board, $column, $board_item] = createTimeTrackingBoard();
    $board_item->values()->create(['column_id' => $column->id, 'value' => ['seconds' => 7200, 'running_since' => null]]);

    $this->actingAs(User::factory()->create(), 'api')
        ->getJson(timeSessionsUrl($board, $board_item, $column))
        ->assertOk()
        ->assertJsonCount(1, 'sessions')
        ->assertJsonPath('sessions.0.duration_seconds', 7200)
        ->assertJsonPath('value.seconds', 7200);
});

test('only board owners log time for other people or change their sessions', function () {
    Carbon::setTestNow('2026-12-08 12:00:00');
    [$board, $column, $board_item] = createTimeTrackingBoard();
    $board->update(['edit_permission' => 'content']);
    $member = User::factory()->create();
    $other = User::factory()->create();
    addBoardMembers($board, $member, $other);

    $this->actingAs($member, 'api')->postJson(timeSessionsUrl($board, $board_item, $column), [
        'started_at' => '2026-12-08T08:00:00Z', 'ended_at' => '2026-12-08T09:00:00Z', 'user_id' => $other->id,
    ])->assertForbidden();

    $session = BoardItemTimeSession::create([
        'item_id' => $board_item->id, 'column_id' => $column->id, 'user_id' => $other->id,
        'started_at' => '2026-12-08 08:00:00', 'ended_at' => '2026-12-08 09:00:00', 'duration_seconds' => 3600,
    ]);

    $this->actingAs($member, 'api')->deleteJson(timeSessionsUrl($board, $board_item, $column, "/{$session->id}"))->assertForbidden();
    $this->actingAs($member, 'api')->deleteJson(timeSessionsUrl($board, $board_item, $column))->assertForbidden();

    // The board creator is an owner.
    $owner = User::find($board->created_by_id) ?? tap(User::factory()->create(), fn (User $user) => $board->update(['created_by_id' => $user->id]));
    $this->actingAs($owner, 'api')->postJson(timeSessionsUrl($board, $board_item, $column), [
        'started_at' => '2026-12-08T10:00:00Z', 'ended_at' => '2026-12-08T11:00:00Z', 'user_id' => $other->id,
    ])->assertCreated()->assertJsonPath('can_manage_others', true);
});

test('the log exports to Excel', function () {
    [$board, $column, $board_item] = createTimeTrackingBoard();
    $board_item->values()->create(['column_id' => $column->id, 'value' => ['seconds' => 60, 'running_since' => null]]);

    $this->actingAs(User::factory()->create(), 'api')
        ->get(timeSessionsUrl($board, $board_item, $column, '/export?timezone=America/New_York'))
        ->assertOk()
        ->assertDownload('task_1_time_tracking.xlsx');
});
