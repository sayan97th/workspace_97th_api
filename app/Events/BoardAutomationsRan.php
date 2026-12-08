<?php

namespace App\Events;

use App\Services\Board\AutomationEffectCollector;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Fired once the automations of a chain finished on a board, see {@see AutomationEffectCollector}.
 * Every open view of that board reloads the listed rows (and its groups when
 * `needs_structure_refresh`), so the result shows without a page refresh.
 *
 * Sent right away rather than through the queue: the whole point is that it is instant, and a
 * busy or stopped queue worker must not delay it. Carries ids and the run log lines only.
 */
class BoardAutomationsRan implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /**
     * @param  array<int, int>  $item_ids  root item ids to reload
     * @param  array<int, array<string, mixed>>  $runs  the run log lines, see {@see AutomationEffectCollector::recordRun()}
     * @param  array<int, array<string, mixed>>  $scheduled  short waits that just started, see {@see AutomationEffectCollector::recordScheduled()}
     * @param  array<int, array<string, mixed>>  $cancelled  waits cancelled before they were over, see {@see AutomationEffectCollector::recordCancelled()}
     * @param  bool  $is_detached  sent from the queue or the scheduler, no response carries the same effects
     */
    public function __construct(
        public int $board_id,
        public string $broadcast_id,
        public ?int $actor_id,
        public array $item_ids,
        public bool $needs_structure_refresh,
        public array $runs,
        public array $scheduled = [],
        public array $cancelled = [],
        public bool $is_detached = false,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('board-automations.'.$this->board_id)];
    }

    public function broadcastAs(): string
    {
        return 'board_automations_ran';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'board_id' => $this->board_id,
            'broadcast_id' => $this->broadcast_id,
            'actor_id' => $this->actor_id,
            'item_ids' => $this->item_ids,
            'needs_structure_refresh' => $this->needs_structure_refresh,
            'runs' => array_slice($this->runs, -10),
            'scheduled' => array_slice($this->scheduled, -50),
            'cancelled' => array_slice($this->cancelled, -50),
            'is_detached' => $this->is_detached,
        ];
    }
}
