<?php

namespace App\Jobs\Automations;

use App\Models\BoardAutomation;
use App\Services\Board\BoardAutomationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Continues one automation run waiting behind a short "wait" step ({@see BoardAutomation::ACTION_WAIT})
 * the moment the wait is over, instead of at the next `automations:run-delayed` tick, which only
 * runs once a minute. "When Status changes to Done, wait 3 seconds, move the item to Completed"
 * moves the item after 3 seconds, not after up to a minute.
 *
 * The scheduler stays the safety net: when the queue is down the run still continues on its next
 * tick. Both claim the run before continuing it, so it never runs twice. A run that was cancelled
 * meanwhile (the status changed again) or is not due yet (a sync queue runs the job right away)
 * is left alone.
 */
class ContinueDelayedAutomationRunJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public int $delayed_run_id) {}

    public function handle(BoardAutomationService $automation_service): void
    {
        $automation_service->continueDelayedRunById($this->delayed_run_id);
    }
}
