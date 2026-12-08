<?php

namespace App\Services\Board;

use App\Models\BoardColumn;
use App\Models\BoardItem;
use App\Models\BoardItemValue;
use App\Models\Notification;
use App\Models\User;
use App\Models\WorkspaceNavigationItem;
use App\Services\Notification\NotificationService;
use App\Support\BoardMembers;

/**
 * Writes cell values for a board item. Shared by the inline cell edit, the
 * bulk "Edit column" action and the comment composer's "Assign" action so all
 * of them get the same side effects: the "Assigned you" notification, board
 * automations and the item activity entry the Update Feed shows. A write an
 * automation makes is also written down in its run's journal, for "Undo". A
 * changed date also reschedules the items that depend on it, and a two-way
 * Connect boards link is mirrored on the connected item.
 */
class BoardItemValueService
{
    public function __construct(
        private readonly NotificationService $notification_service,
        private readonly BoardAutomationService $automation_service,
        private readonly BoardItemActivityService $activity_service,
        private readonly BoardAutomationRunJournal $journal,
        private readonly BoardDependencyScheduler $dependency_scheduler,
        private readonly ConnectBoardColumnService $connect_service,
        private readonly BoardItemIdAssigner $item_id_assigner,
        private readonly TimeTrackingSessionService $time_tracking,
    ) {}

    /**
     * Upserts one {@link BoardItemValue} per entry in `$values`, silently
     * skipping any column id that doesn't belong to this item's own tab
     * (columns are per-tab, so a column from a different tab of the same
     * board is rejected too, not just columns from other boards).
     *
     * People newly added to a people-type column must have been added to the
     * board ({@see keepOnlyBoardMembers()}). When `$actor` is given, they
     * trigger an "Assigned you" notification, see {@see notifyNewlyAssignedPeople()}.
     * `$record_activity` is switched off while an item is being created, since
     * its starting values are not changes.
     *
     * @param  array<string, mixed>  $values
     */
    public function sync(WorkspaceNavigationItem $item, BoardItem $board_item, array $values, ?User $actor = null, bool $record_activity = true): void
    {
        // A subitem may only be assigned values for subitem-scoped columns,
        // and a root item only for item-scoped ones, the two column sets are
        // independent, mirroring how monday.com's subitems carry their own
        // separate columns rather than reusing the parent item's.
        $scope = $board_item->parent_id === null ? BoardColumn::SCOPE_ITEM : BoardColumn::SCOPE_SUBITEM;

        $valid_columns = BoardColumn::where('board_view_id', $board_item->group->board_view_id)
            ->where('scope', $scope)
            ->whereIn('id', array_map('intval', array_keys($values)))
            ->get(['id', 'type', 'config', 'label'])
            ->keyBy('id');

        foreach ($values as $column_id => $value) {
            $column = $valid_columns->get((int) $column_id);
            if (! $column) {
                continue;
            }

            $old_value = BoardItemValue::where('item_id', $board_item->id)->where('column_id', $column->id)->first()?->value;

            if ($column->type === BoardColumn::TYPE_PEOPLE) {
                $value = $this->keepOnlyBoardMembers($item, $old_value, $value);

                if ($actor) {
                    $this->notifyNewlyAssignedPeople($item, $board_item, $column, $value, $actor);
                }
            }

            if ($column->type === BoardColumn::TYPE_TIME_TRACKING) {
                // The Time Tracking Log's sessions decide the total, see TimeTrackingSessionService.
                // It writes the value row itself, under a lock, and hands back what it replaced.
                [$old_value, $value] = $this->time_tracking->resolveWrite($board_item, $column, $value, $actor);
            } else {
                $board_item->values()->updateOrCreate(
                    ['column_id' => $column->id],
                    ['value' => $value]
                );
            }

            if ($record_activity) {
                $this->activity_service->record($board_item, $column, $old_value, $value, $actor);
            }

            if (! $this->automation_service->valuesAreEqual($old_value, $value)) {
                $this->journal->valueChanged($board_item, $column->id, $old_value, $value);
            }

            $this->automation_service->handleValueChanged($board_item, $column, $old_value, $value, $actor);

            // Moves the dates of items that depend on this one, see BoardDependencyScheduler.
            $this->dependency_scheduler->handleValueChanged($board_item, $column, $old_value, $value, $actor);

            // A two-way Connect boards column shows the same link from the connected item's side too.
            $this->connect_service->syncReverseLinks($board_item, $column, $old_value, $value);
        }
    }

    /**
     * Fills every Item ID (Auto-number) column in this item's scope with the
     * item's own id, see {@see BoardItemIdAssigner}. Safe to call from item
     * creation, duplication and form submissions, a client supplied value
     * never wins over it.
     */
    public function assignAutoNumbers(BoardItem $board_item, string $scope): void
    {
        $this->item_id_assigner->assignToItem($board_item, $board_item->group->board_view_id, $scope);
    }

    /**
     * Drops the people a write adds to a People column who were not added to the board, so nobody
     * outside it can be assigned (or notified about it), see {@see BoardMembers}. People already
     * stored in the cell stay, so an item keeps showing someone who later lost access until it is
     * changed by hand.
     */
    private function keepOnlyBoardMembers(WorkspaceNavigationItem $item, mixed $old_value, mixed $new_value): mixed
    {
        if (! is_array($new_value) || $new_value === []) {
            return $new_value;
        }

        $existing_ids = collect(is_array($old_value) ? $old_value : [])->map(fn ($id) => (string) $id)->flip();
        $added_ids = collect($new_value)->reject(fn ($id) => $existing_ids->has((string) $id));

        if ($added_ids->isEmpty()) {
            return $new_value;
        }

        $member_ids = BoardMembers::onlyMembers($item, $added_ids)->map(fn (int $id) => (string) $id)->flip();

        return array_values(array_filter(
            $new_value,
            fn ($id) => $existing_ids->has((string) $id) || $member_ids->has((string) $id)
        ));
    }

    /**
     * Notifies every person newly added to a people-type column value
     * (comparing against the currently-stored value), skipping self-assignment.
     * No-ops entirely when the column's own `config.notify_on_assignment` has
     * been switched off (see the People cell picker's bottom toggle,
     * persisted per-column via `BoardColumnController::update()`), which
     * takes precedence over, and is checked before ever touching, each
     * recipient's own personal notification preferences.
     */
    private function notifyNewlyAssignedPeople(WorkspaceNavigationItem $item, BoardItem $board_item, BoardColumn $column, mixed $new_value, User $actor): void
    {
        if (($column->config['notify_on_assignment'] ?? true) === false) {
            return;
        }

        $existing_value = BoardItemValue::where('item_id', $board_item->id)->where('column_id', $column->id)->first();
        $existing_ids = is_array($existing_value?->value) ? $existing_value->value : [];
        $new_ids = is_array($new_value) ? $new_value : [];

        foreach (array_diff($new_ids, $existing_ids) as $newly_added_id) {
            if ($person = User::find($newly_added_id)) {
                $this->notification_service->notify(
                    recipient: $person,
                    actor: $actor,
                    type: Notification::TYPE_ASSIGNED,
                    board: $item,
                    action_label: 'Assigned you',
                    action_target: sprintf('to "%s" on the Board "%s"', $board_item->name, $item->label),
                    link: "/boards/{$item->id}/pulses/{$board_item->id}",
                    board_item: $board_item,
                );
            }
        }
    }
}
