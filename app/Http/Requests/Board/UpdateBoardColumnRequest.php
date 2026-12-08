<?php

namespace App\Http\Requests\Board;

use App\Models\BoardColumn;
use App\Rules\ValidFormulaExpression;
use App\Services\Board\ConnectBoardColumnService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateBoardColumnRequest extends FormRequest
{
    /**
     * Some column settings name other columns of the same table: a Progress tracking column's
     * `progress_columns`, a Date column's `deadline.status_column_id` (a Status column) and its
     * optional `deadline.people_column_id` (a People column). The frontend sends the
     * whole config back on every settings save, so references to a Status column deleted since
     * or one deleted since are dropped here, and they never fail an unrelated save.
     */
    protected function prepareForValidation(): void
    {
        $column = $this->route('column');
        $config = $this->input('config');
        $has_progress_columns = is_array($config) && is_array($config['progress_columns'] ?? null);
        $has_deadline_status = is_array($config) && is_array($config['deadline'] ?? null) && ($config['deadline']['status_column_id'] ?? null) !== null;
        $has_deadline_people = is_array($config) && is_array($config['deadline'] ?? null) && ($config['deadline']['people_column_id'] ?? null) !== null;
        if (! $column instanceof BoardColumn || (! $has_progress_columns && ! $has_deadline_status && ! $has_deadline_people)) {
            return;
        }

        $sibling_ids_by_type = BoardColumn::query()
            ->where('board_view_id', $column->board_view_id)
            ->where('scope', $column->scope)
            ->whereIn('type', [BoardColumn::TYPE_STATUS, BoardColumn::TYPE_PEOPLE])
            ->get(['id', 'type'])
            ->groupBy('type')
            ->map(fn ($columns) => $columns->pluck('id')->all());
        $status_column_ids = $sibling_ids_by_type->get(BoardColumn::TYPE_STATUS, []);
        $people_column_ids = $sibling_ids_by_type->get(BoardColumn::TYPE_PEOPLE, []);

        if ($has_progress_columns) {
            $config['progress_columns'] = array_values(array_filter(
                $config['progress_columns'],
                fn ($entry) => is_array($entry) && in_array((int) ($entry['column_id'] ?? 0), $status_column_ids, true),
            ));
        }

        if ($has_deadline_status && ! in_array((int) $config['deadline']['status_column_id'], $status_column_ids, true)) {
            $config['deadline']['status_column_id'] = null;
        }

        if ($has_deadline_people && ! in_array((int) $config['deadline']['people_column_id'], $people_column_ids, true)) {
            $config['deadline']['people_column_id'] = null;
        }

        $this->merge(['config' => $config]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $column = $this->route('column');

        return [
            'label' => ['sometimes', 'string', 'max:255'],
            'type' => ['sometimes', 'string', Rule::in(BoardColumn::TYPES)],
            'width' => ['sometimes', 'integer', 'min:40', 'max:600'],
            'config' => ['sometimes', 'nullable', 'array'],
            'config.options' => ['sometimes', 'array'],
            'config.options.*.id' => ['required', 'string', 'max:100'],
            'config.options.*.label' => ['required', 'string', 'max:255'],
            'config.options.*.color' => ['required', 'string', 'max:20'],
            'config.options.*.is_active' => ['sometimes', 'boolean'],
            'config.options.*.description' => ['sometimes', 'nullable', 'string', 'max:500'],
            // People columns only: whether assigning someone here notifies
            // them (in-app + email) — the People cell picker's bottom toggle.
            'config.notify_on_assignment' => ['sometimes', 'boolean'],
            // Formula columns only: the saved expression, columns referenced by id like `{#12}`, checked against this column's own tab and scope.
            'config.expression' => [
                'sometimes', 'string', 'min:1', 'max:2000',
                new ValidFormulaExpression(
                    $column instanceof BoardColumn ? $column->board_view_id : null,
                    $column instanceof BoardColumn ? $column->scope : BoardColumn::SCOPE_ITEM,
                    $column instanceof BoardColumn ? $column->id : null,
                ),
            ],
            // Legacy fixed-operation form, still accepted: the operation applied to `source_column_ids`, in row order.
            'config.operation' => ['sometimes', 'string', Rule::in(['sum', 'subtract', 'multiply', 'divide', 'concat'])],
            'config.source_column_ids' => ['sometimes', 'array', 'min:1'],
            'config.source_column_ids.*' => ['integer', Rule::exists('board_columns', 'id')],
            // Button columns only: the text on the button and its color.
            'config.button_label' => ['sometimes', 'string', 'max:40'],
            'config.button_color' => ['sometimes', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            // Connect-board columns only: the other board this column's cells link items on.
            'config.linked_board_id' => ['sometimes', 'integer', Rule::exists('workspace_navigation_items', 'id')],
            // Connect-board columns only: every connected board (`linked_board_id` is the first one), whether a cell may hold several items,
            // and the two-way link, all saved through the column's own "connect-settings" endpoint. Kept here so other config saves keep them.
            'config.linked_board_ids' => ['sometimes', 'array', 'max:'.ConnectBoardColumnService::MAX_LINKED_BOARDS],
            'config.linked_board_ids.*' => ['integer', Rule::exists('workspace_navigation_items', 'id')],
            'config.allow_multiple_items' => ['sometimes', 'boolean'],
            'config.two_way' => ['sometimes', 'boolean'],
            'config.reverse_column_id' => ['sometimes', 'integer', Rule::exists('board_columns', 'id')->where(fn ($query) => $query->where('type', BoardColumn::TYPE_CONNECT_BOARD))],
            // Mirror columns only: which of this tab's own connect-board columns to read through, and which column on that linked board to display.
            'config.source_column_id' => ['sometimes', 'integer', Rule::exists('board_columns', 'id')->where(fn ($query) => $query->where('type', BoardColumn::TYPE_CONNECT_BOARD))],
            'config.mirrored_column_id' => ['sometimes', 'integer', Rule::exists('board_columns', 'id')],
            // Validation rules, settable on any column kind — see `StoreBoardColumnRequest`'s own comment.
            // Any column: the description the header's info popover shows ("Column description").
            // Hour columns only: 12 hour ("2:30 PM") or 24 hour ("14:30") display.
            'config.hour_format' => ['sometimes', Rule::in(['12', '24'])],
            // Rating columns only: how many symbols the scale has, and which symbol draws it.
            'config.rating_max' => ['sometimes', 'integer', 'min:1', 'max:'.BoardColumn::RATING_MAX_LIMIT],
            'config.rating_icon' => ['sometimes', Rule::in(BoardColumn::RATING_ICONS)],
            'config.description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            // People columns only: new items start with their creator assigned (Reporter), see BoardPeopleAutoAssigner.
            'config.auto_assign_creator' => ['sometimes', 'boolean'],
            // Any column: the column menu's "Hide column summary", leaves its cell in the group summary footer empty.
            'config.hide_summary' => ['sometimes', 'boolean'],
            'config.validation' => ['sometimes', 'nullable', 'array'],
            'config.validation.required' => ['sometimes', 'boolean'],
            'config.validation.min' => ['sometimes', 'nullable', 'numeric'],
            'config.validation.max' => ['sometimes', 'nullable', 'numeric'],
            'config.validation.pattern' => ['sometimes', 'nullable', 'string', 'max:500'],
            // Number columns only: which aggregation the Table view's group summary footer shows for this column. Defaults to "sum" when unset.
            'config.aggregation' => ['sometimes', 'nullable', 'string', Rule::in(['sum', 'avg', 'min', 'max', 'count'])],
            // Date columns only: notifies everyone assigned in a People column on the same item once the date is this many days away — see DueDateReminderService.
            // Dependency columns only: which Date or Timeline column of the same table they schedule, how, and whether lags count working days only.
            'config.date_column_id' => ['sometimes', 'nullable', 'integer', Rule::exists('board_columns', 'id')->where(fn ($query) => $query
                ->whereIn('type', [BoardColumn::TYPE_DATE, BoardColumn::TYPE_TIMELINE])
                ->when($column instanceof BoardColumn, fn ($same_table) => $same_table->where('board_view_id', $column->board_view_id)->where('scope', $column->scope)))],
            'config.dependency_mode' => ['sometimes', 'string', Rule::in(BoardColumn::DEPENDENCY_MODES)],
            'config.use_working_days' => ['sometimes', 'boolean'],
            // Progress tracking columns only: the Status columns of the same table it tracks and each one's weight in percent.
            // Null (or unset) tracks every Status column with the same weight.
            'config.progress_columns' => ['sometimes', 'nullable', 'array', 'max:50'],
            'config.progress_columns.*.column_id' => ['required', 'integer', 'distinct', Rule::exists('board_columns', 'id')->where(fn ($query) => $query
                ->where('type', BoardColumn::TYPE_STATUS)
                ->when($column instanceof BoardColumn, fn ($same_table) => $same_table->where('board_view_id', $column->board_view_id)->where('scope', $column->scope)))],
            'config.progress_columns.*.weight' => ['required', 'integer', 'min:0', 'max:100'],
            'config.reminder' => ['sometimes', 'nullable', 'array'],
            'config.reminder.enabled' => ['sometimes', 'boolean'],
            'config.reminder.days_before' => ['sometimes', 'integer', 'min:0', 'max:365'],
            // Date columns only: fill new items with their creation date, see BoardDateAutoFiller.
            'config.auto_fill' => ['sometimes', 'nullable', 'array'],
            'config.auto_fill.enabled' => ['sometimes', 'boolean'],
            'config.auto_fill.include_time' => ['sometimes', 'boolean'],
            // Date columns only: monday's Deadline mode, the countdown pie, overdue alert and done check
            // drawn next to each date. `status_column_id` is the Status column of the same table that tells
            // when an item is done, `done_label_ids` its labels that count as done.
            'config.deadline' => ['sometimes', 'nullable', 'array'],
            'config.deadline.enabled' => ['sometimes', 'boolean'],
            'config.deadline.status_column_id' => ['sometimes', 'nullable', 'integer', Rule::exists('board_columns', 'id')->where(fn ($query) => $query
                ->where('type', BoardColumn::TYPE_STATUS)
                ->when($column instanceof BoardColumn, fn ($same_table) => $same_table->where('board_view_id', $column->board_view_id)->where('scope', $column->scope)))],
            'config.deadline.people_column_id' => ['sometimes', 'nullable', 'integer', Rule::exists('board_columns', 'id')->where(fn ($query) => $query
                ->where('type', BoardColumn::TYPE_PEOPLE)
                ->when($column instanceof BoardColumn, fn ($same_table) => $same_table->where('board_view_id', $column->board_view_id)->where('scope', $column->scope)))],
            'config.deadline.done_label_ids' => ['sometimes', 'array', 'max:100'],
            'config.deadline.done_label_ids.*' => ['string', 'max:100'],
            // Date, Creation log and Last updated columns: how the cells show their dates. Display only, values never change.
            'config.date_display' => ['sometimes', 'nullable', 'array'],
            'config.date_display.format' => ['required_with:config.date_display', 'string', Rule::in(BoardColumn::DATE_DISPLAY_FORMATS)],
            'config.date_display.time_format' => ['sometimes', 'string', Rule::in(['12', '24'])],
            'config.date_display.show_time' => ['sometimes', 'boolean'],
            'hideable' => ['sometimes', 'boolean'],
            'pinnable' => ['sometimes', 'boolean'],
        ];
    }
}
