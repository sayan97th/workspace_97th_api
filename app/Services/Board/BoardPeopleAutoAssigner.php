<?php

namespace App\Services\Board;

use App\Models\BoardColumn;
use App\Models\BoardGroup;
use App\Models\BoardItem;
use App\Models\BoardItemValue;
use App\Support\BoardMembers;
use Illuminate\Support\Collection;

/**
 * Writes the item's creator into People columns on the server, the way a
 * "Reporter" column works: it reads and edits like any People column, it
 * just starts out with the person who created the item.
 *
 * - A People column with `config.auto_assign_creator` gets the item's creator
 *   the moment a new item lands on its tab (see {@see fillItem()}).
 * - "Fill empty cells", a new Reporter column and a Creation log column
 *   changed into a People column write each item's creator into the cells
 *   that are still empty (see {@see fillEmptyCells()}).
 *
 * A cell that already holds people is never overwritten, so a person someone
 * picked, or one a client sent along with the new item, always wins. Items
 * without a known creator (imported rows, some automations) are left empty.
 *
 * Values are written as `["<user id>"]`, the same shape the People cell's
 * picker stores, and no "Assigned you" notification is sent, since the
 * creator is the one who made the item.
 *
 * Like any People column a Reporter only ever holds people added to the board
 * (see {@see BoardMembers}): a creator who cannot open it, such as the author
 * of an item moved in from another board or someone removed from a private
 * board, or a deactivated account, leaves the cell empty.
 */
class BoardPeopleAutoAssigner
{
    /**
     * Assigns the item's creator in every auto assign People column of the
     * tab and scope the item lives in, leaving cells that already hold people.
     */
    public function fillItem(BoardItem $board_item, int $board_view_id, string $scope): void
    {
        if ($board_item->created_by_id === null) {
            return;
        }

        $columns = $this->autoAssignColumns($board_view_id, $scope);
        if ($columns->isEmpty()) {
            return;
        }

        $board = $board_item->board;
        if ($board === null || ! BoardMembers::includes($board, $board_item->created_by_id)) {
            return;
        }

        $filled_column_ids = BoardItemValue::where('item_id', $board_item->id)
            ->whereIn('column_id', $columns->pluck('id'))
            ->get(['column_id', 'value'])
            ->filter(fn (BoardItemValue $value) => ! self::isEmptyValue($value->value))
            ->pluck('column_id')
            ->all();

        foreach ($columns as $column) {
            if (in_array($column->id, $filled_column_ids, true)) {
                continue;
            }

            BoardItemValue::updateOrCreate(
                ['item_id' => $board_item->id, 'column_id' => $column->id],
                ['value' => self::valueFor($board_item->created_by_id)],
            );
        }
    }

    /**
     * Assigns a new item to the person who created it (monday.com parity, asked
     * for by the client): the creator lands in the first People column of the
     * item's tab, so a task made on a board filtered to "assigned to me" never
     * disappears. A Reporter column (auto assign creator) is skipped when picking
     * that column, it already holds the creator on its own.
     *
     * Only root items get it (subitems keep their own columns empty), and only
     * when that column is still empty: people the request sent along, or that
     * an earlier step filled in, are never replaced. No notification is sent
     * (assigning yourself never notifies). Returns the column it filled, or null.
     */
    public function assignCreatorToFirstPeopleColumn(BoardItem $board_item): ?BoardColumn
    {
        if ($board_item->parent_id !== null || $board_item->created_by_id === null) {
            return null;
        }

        $board_view_id = $board_item->group?->board_view_id;
        if ($board_view_id === null) {
            return null;
        }

        $column = BoardColumn::where('board_view_id', $board_view_id)
            ->where('scope', BoardColumn::SCOPE_ITEM)
            ->where('type', BoardColumn::TYPE_PEOPLE)
            ->orderBy('position')
            ->orderBy('id')
            ->get(['id', 'type', 'config', 'position'])
            ->first(fn (BoardColumn $candidate) => ! $candidate->autoAssignsCreator());
        if ($column === null) {
            return null;
        }

        $board = $board_item->board;
        if ($board === null || ! BoardMembers::includes($board, $board_item->created_by_id)) {
            return null;
        }

        $current = BoardItemValue::where('item_id', $board_item->id)->where('column_id', $column->id)->first();
        if ($current !== null && ! self::isEmptyValue($current->value)) {
            return null;
        }

        BoardItemValue::updateOrCreate(
            ['item_id' => $board_item->id, 'column_id' => $column->id],
            ['value' => self::valueFor($board_item->created_by_id)],
        );

        return $column;
    }

    /**
     * The tab's People columns of `$scope` that assign each new item's creator.
     *
     * @return Collection<int, BoardColumn>
     */
    public function autoAssignColumns(int $board_view_id, string $scope): Collection
    {
        return BoardColumn::where('board_view_id', $board_view_id)
            ->where('scope', $scope)
            ->where('type', BoardColumn::TYPE_PEOPLE)
            ->get(['id', 'type', 'config'])
            ->filter(fn (BoardColumn $column) => $column->autoAssignsCreator())
            ->values();
    }

    /**
     * Writes each item's creator into the column's empty cells, subitems
     * included for a subitem column, and returns what it wrote keyed by item
     * id, so the caller can patch its rows in place.
     *
     * @return array<int, array<int, string>>
     */
    public function fillEmptyCells(BoardColumn $column): array
    {
        if ($column->type !== BoardColumn::TYPE_PEOPLE) {
            return [];
        }

        $board = $column->board;
        if ($board === null) {
            return [];
        }

        $member_ids = BoardMembers::ids($board)->flip();
        $group_ids = BoardGroup::where('board_view_id', $column->board_view_id)->pluck('id');
        $filled = [];

        BoardItem::query()
            ->whereIn('group_id', $group_ids)
            ->whereNotNull('created_by_id')
            ->when(
                $column->scope === BoardColumn::SCOPE_SUBITEM,
                fn ($query) => $query->whereNotNull('parent_id'),
                fn ($query) => $query->whereNull('parent_id'),
            )
            ->with(['values' => fn ($query) => $query->where('column_id', $column->id)])
            ->select(['id', 'created_by_id'])
            ->chunkById(500, function ($board_items) use ($column, $member_ids, &$filled) {
                foreach ($board_items as $board_item) {
                    if (! $member_ids->has((int) $board_item->created_by_id)) {
                        continue;
                    }

                    $current = $board_item->values->first();
                    if ($current !== null && ! self::isEmptyValue($current->value)) {
                        continue;
                    }

                    $value = self::valueFor($board_item->created_by_id);
                    BoardItemValue::updateOrCreate(
                        ['item_id' => $board_item->id, 'column_id' => $column->id],
                        ['value' => $value],
                    );
                    $filled[$board_item->id] = $value;
                }
            });

        return $filled;
    }

    /**
     * Whether a stored People cell holds nobody, the only cells this class ever
     * writes to. Anything that isn't a list of ids counts as empty too, like
     * the dates a Creation log column kept from when it was a Date column.
     */
    public static function isEmptyValue(mixed $value): bool
    {
        if (! is_array($value)) {
            return true;
        }

        return array_filter($value, fn ($id) => is_numeric($id)) === [];
    }

    /**
     * @return array<int, string>
     */
    private static function valueFor(int $user_id): array
    {
        return [(string) $user_id];
    }
}
