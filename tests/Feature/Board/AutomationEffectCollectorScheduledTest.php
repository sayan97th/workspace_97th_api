<?php

use App\Events\BoardAutomationsRan;
use App\Models\BoardAutomation;
use App\Models\BoardAutomationDelayedRun;
use App\Models\BoardGroup;
use App\Models\BoardItem;
use App\Models\BoardView;
use App\Models\Workspace;
use App\Models\WorkspaceNavigationItem;
use App\Services\Board\AutomationEffectCollector;
use App\Services\Board\AutomationRunContext;
use Illuminate\Support\Facades\Event;

/*
 * The collector side of "wait, then move": what the board learns about a move that just started
 * (`scheduled`) or will not happen (`cancelled`), in the response and over the socket.
 */

/**
 * @return array{automation: BoardAutomation, delayed: BoardAutomationDelayedRun, item: BoardItem, target: BoardGroup}
 */
function collectorScheduledSetup(string $next_action = 'move_to_group'): array
{
    $workspace = Workspace::factory()->create();
    $board = WorkspaceNavigationItem::factory()->create(['workspace_id' => $workspace->id, 'type' => WorkspaceNavigationItem::TYPE_LEAF, 'parent_id' => null]);
    $view = BoardView::factory()->create(['board_id' => $board->id, 'is_primary' => true]);
    $source = BoardGroup::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'name' => 'Review']);
    $target = BoardGroup::factory()->create(['board_id' => $board->id, 'board_view_id' => $view->id, 'name' => 'Completed', 'accent_color' => '#60943f']);
    $item = $board->items()->create(['group_id' => $source->id, 'name' => 'Task', 'position' => 0]);
    $actions = [
        ['type' => 'wait', 'params' => ['amount' => 3, 'unit' => 'seconds', 'recheck_trigger' => true]],
        ['type' => $next_action, 'params' => ['target_group_id' => $target->id]],
    ];
    $automation = BoardAutomation::create([
        'board_id' => $board->id, 'board_view_id' => $view->id, 'is_enabled' => true, 'name' => 'Done to Completed',
        'trigger_type' => BoardAutomation::TRIGGER_STATUS_CHANGED,
        'action_type' => 'wait', 'action_params' => $actions[0]['params'], 'actions' => $actions,
    ]);
    $delayed = BoardAutomationDelayedRun::create([
        'automation_id' => $automation->id, 'board_id' => $board->id, 'board_view_id' => $view->id, 'board_item_id' => $item->id,
        'run_uuid' => 'run-1', 'branch' => 'then', 'next_action_index' => 1, 'recheck_trigger' => true,
        'run_at' => now()->addSeconds(3), 'status' => BoardAutomationDelayedRun::STATUS_PENDING,
    ]);

    return ['automation' => $automation, 'delayed' => $delayed, 'item' => $item, 'target' => $target];
}

test('a scheduled move lands in the response with its destination group', function () {
    $setup = collectorScheduledSetup();
    $collector = new AutomationEffectCollector(new AutomationRunContext);

    $collector->recordScheduled($setup['automation'], $setup['delayed'], $setup['item'], $setup['automation']->resolvedActions()[1]);

    expect($collector->hasEffects())->toBeTrue();
    $payload = $collector->responsePayload();
    expect($payload['scheduled'][0])->toMatchArray([
        'delayed_run_id' => $setup['delayed']->id,
        'run_uuid' => 'run-1',
        'automation_name' => 'Done to Completed',
        'item_id' => $setup['item']->id,
        'action_type' => 'move_to_group',
        'target_group_id' => $setup['target']->id,
        'target_group_name' => 'Completed',
        'target_group_color' => '#60943f',
        'run_at' => $setup['delayed']->run_at->toIso8601String(),
    ]);
    // The board is listed so it reacts, with nothing to reload yet.
    expect($payload['boards'])->toBe([['board_id' => $setup['automation']->board_id, 'item_ids' => [], 'needs_structure_refresh' => false]]);
    expect($payload['cancelled'])->toBe([]);
});

test('a wait in front of another action is announced without a group', function () {
    $setup = collectorScheduledSetup('notify_person');
    $collector = new AutomationEffectCollector(new AutomationRunContext);

    $collector->recordScheduled($setup['automation'], $setup['delayed'], $setup['item'], $setup['automation']->resolvedActions()[1]);

    expect($collector->responsePayload()['scheduled'][0])->toMatchArray(['action_type' => 'notify_person', 'target_group_id' => null, 'target_group_name' => null]);
});

test('a cancelled wait is reported by run and item', function () {
    $setup = collectorScheduledSetup();
    $collector = new AutomationEffectCollector(new AutomationRunContext);

    $collector->recordCancelled($setup['delayed']);

    expect($collector->responsePayload()['cancelled'])->toBe([[
        'board_id' => $setup['automation']->board_id,
        'delayed_run_id' => $setup['delayed']->id,
        'item_id' => $setup['item']->id,
    ]]);
});

test('a test run never announces a move', function () {
    $setup = collectorScheduledSetup();
    $context = new AutomationRunContext;
    $context->setDryRun(true);
    $collector = new AutomationEffectCollector($context);

    $collector->recordScheduled($setup['automation'], $setup['delayed'], $setup['item'], $setup['automation']->resolvedActions()[1]);
    $collector->recordCancelled($setup['delayed']);

    expect($collector->hasEffects())->toBeFalse();
    expect($collector->responsePayload())->toBeNull();
});

test('the socket carries scheduled and cancelled moves once, and says whether no response carries them', function () {
    Event::fake([BoardAutomationsRan::class]);
    $setup = collectorScheduledSetup();
    $collector = new AutomationEffectCollector(new AutomationRunContext);

    $collector->recordScheduled($setup['automation'], $setup['delayed'], $setup['item'], $setup['automation']->resolvedActions()[1]);
    $collector->broadcastPending();
    // Nothing new: nothing sent.
    $collector->broadcastPending();

    $collector->markDetached();
    $collector->recordCancelled($setup['delayed']);
    $collector->broadcastPending();

    $events = Event::dispatched(BoardAutomationsRan::class)->map(fn (array $call) => $call[0]);
    expect($events)->toHaveCount(2);

    $first = $events[0]->broadcastWith();
    expect($first['scheduled'])->toHaveCount(1)
        ->and($first['cancelled'])->toBe([])
        ->and($first['is_detached'])->toBeFalse();

    $second = $events[1]->broadcastWith();
    expect($second['scheduled'])->toBe([])
        ->and($second['cancelled'][0]['delayed_run_id'])->toBe($setup['delayed']->id)
        ->and($second['is_detached'])->toBeTrue();

    expect($collector->responsePayload()['broadcast_ids'])->toHaveCount(2);
});
