<?php

namespace App\Services\Board;

use App\Models\BoardColumn;
use App\Models\BoardDueDateReminderRun;
use App\Models\BoardItemValue;
use App\Models\Notification;
use App\Models\User;
use App\Services\Notification\NotificationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Scans every Date and Timeline column with a reminder configured (`config.reminder =
 * {enabled, days_before}`, the column menu's Settings > "Set due date reminders") and notifies
 * the people on each item whose due date is `days_before` days away. A Date cell's due date is
 * its day (a time, when set, is ignored), a Timeline's is its end date, like monday.com.
 *
 * When the column is also in Deadline mode (`config.deadline`), items whose Status reads one of
 * its done labels are skipped, and its owner People column, when set, is the only one notified.
 * Otherwise every People column of the item's table is.
 *
 * Mirrors {@see BoardAutomationService::runDueDateTriggers()}'s scan-and-dedupe shape: daily
 * scheduled command, {@see BoardDueDateReminderRun} dedupes so a second run the same day never
 * double-notifies.
 */
class DueDateReminderService
{
    public function __construct(private readonly NotificationService $notification_service) {}

    public function run(): int
    {
        $today = Carbon::today();
        $notified_count = 0;

        $reminder_columns = BoardColumn::query()
            ->whereIn('type', [BoardColumn::TYPE_DATE, BoardColumn::TYPE_TIMELINE])
            ->whereNotNull('config')
            ->whereRaw("JSON_EXTRACT(config, '$.reminder.enabled') = true")
            ->get();

        foreach ($reminder_columns as $column) {
            $days_before = (int) ($column->config['reminder']['days_before'] ?? 0);
            $due_on = $today->copy()->addDays($days_before)->toDateString();
            $deadline = $column->dateDeadline();

            $already_ran_item_ids = BoardDueDateReminderRun::where('column_id', $column->id)
                ->whereDate('ran_on', $today->toDateString())
                ->pluck('board_item_id');

            // The raw JSON holds the day as `"2026-12-08` (a Date, with or without a time) or inside
            // `{"start":..,"end":"2026-12-08"}` (a Timeline): the LIKE narrows the rows, `dueDateOf` decides.
            $due_values = BoardItemValue::where('column_id', $column->id)
                ->where('value', 'like', '%"'.$due_on.'%')
                ->whereNotIn('item_id', $already_ran_item_ids)
                ->with('item.board')
                ->get()
                ->filter(fn (BoardItemValue $value) => $this->dueDateOf($column, $value->value) === $due_on);

            $people_column_ids = $deadline['enabled'] && $deadline['people_column_id'] !== null
                ? collect([$deadline['people_column_id']])
                : BoardColumn::query()
                    ->where('board_view_id', $column->board_view_id)
                    ->where('scope', $column->scope)
                    ->where('type', BoardColumn::TYPE_PEOPLE)
                    ->pluck('id');

            foreach ($due_values as $due_value) {
                // `BoardItem` uses `SoftDeletes`, so this can be null despite the
                // FK cascade, which only ever fires on a hard delete.
                $item = $due_value->item;
                if (! $item || $this->isDeadlineDone($deadline, $item->id)) {
                    continue;
                }

                foreach ($this->recipientIds($item->id, $people_column_ids) as $recipient_id) {
                    $recipient = User::find($recipient_id);
                    if (! $recipient) {
                        continue;
                    }

                    $this->notification_service->notify(
                        recipient: $recipient,
                        actor: null,
                        type: Notification::TYPE_DUE_DATE_REMINDER,
                        board: $item->board,
                        action_label: 'Due date reminder',
                        action_target: sprintf('"%s" is due on "%s"', $item->name, $due_on),
                        link: "/boards/{$item->board_id}/pulses/{$item->id}",
                        board_item: $item,
                    );
                    $notified_count++;
                }

                BoardDueDateReminderRun::create([
                    'column_id' => $column->id,
                    'board_item_id' => $item->id,
                    'ran_on' => $today->toDateString(),
                ]);
            }
        }

        return $notified_count;
    }

    /** The `Y-m-d` day a cell is due: a Date's day, a Timeline's end (its start when it has no end). */
    private function dueDateOf(BoardColumn $column, mixed $value): ?string
    {
        if ($column->type === BoardColumn::TYPE_TIMELINE) {
            $value = is_array($value) ? (($value['end'] ?? null) ?: ($value['start'] ?? null)) : null;
        }

        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value, $match) ? $match[0] : null;
    }

    /**
     * True when the column is in Deadline mode and the item's followed Status reads a done label.
     *
     * @param  array{enabled: bool, status_column_id: int|null, people_column_id: int|null, done_label_ids: array<int, string>}  $deadline
     */
    private function isDeadlineDone(array $deadline, int $item_id): bool
    {
        if (! $deadline['enabled'] || $deadline['status_column_id'] === null || $deadline['done_label_ids'] === []) {
            return false;
        }

        $status_value = BoardItemValue::where('item_id', $item_id)->where('column_id', $deadline['status_column_id'])->first()?->value;

        return is_scalar($status_value) && in_array((string) $status_value, $deadline['done_label_ids'], true);
    }

    /**
     * @param  Collection<int, int>  $people_column_ids
     * @return Collection<int, mixed>
     */
    private function recipientIds(int $item_id, Collection $people_column_ids): Collection
    {
        return BoardItemValue::where('item_id', $item_id)
            ->whereIn('column_id', $people_column_ids)
            ->get()
            ->flatMap(fn (BoardItemValue $value) => is_array($value->value) ? $value->value : [])
            ->unique()
            ->values();
    }
}
