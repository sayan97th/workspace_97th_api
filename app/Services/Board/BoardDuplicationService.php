<?php

namespace App\Services\Board;

use App\Enums\BoardViewType;
use App\Http\Controllers\Board\BoardViewController;
use App\Http\Controllers\Workspace\WorkspaceNavigationItemController;
use App\Models\BoardColumn;
use App\Models\BoardDoc;
use App\Models\BoardView;
use App\Models\WorkspaceNavigationItem;
use App\Support\FormulaReferences;
use Illuminate\Support\Facades\DB;

/**
 * Deep-copies a board view (tab) — its columns, groups, items and cell
 * values, plus its saved filter/sort/display state remapped onto the freshly
 * cloned columns — into a target board. The target is usually the same
 * board the source view belongs to ({@see BoardViewController::duplicate()},
 * "Duplicate this view"), but is a brand-new board when the board options
 * menu's "Duplicate board" duplicates every one of a board's views in turn
 * (see {@see WorkspaceNavigationItemController::duplicate()}).
 */
class BoardDuplicationService
{
    /**
     * @param  array<string, mixed>  $overrides  Attributes to override on the copied view (e.g. `label`, `position`, `is_primary`).
     * @param  array<string, mixed>  $state_overrides  Saved filter/sort/display state to keep on the copy instead of the source's
     *                                                 (the toolbar's "Save as new view"). Still expressed in the source's column and
     *                                                 group ids, which are remapped onto the copy like the source's own state.
     */
    public function duplicateView(BoardView $source, WorkspaceNavigationItem $target_item, array $overrides = [], ?int $created_by_id = null, array $state_overrides = []): BoardView
    {
        return $this->copyViewWithContent($source, $target_item, $overrides, $created_by_id, $state_overrides)['view'];
    }

    /**
     * Copies a tab as a filter view of the same content: no columns, groups or
     * items are cloned, the copy shows the source's data (the Main table for
     * a filter view's copy) and keeps its own copy of the saved filter/sort/
     * display state. Column and group ids stay valid since the data is shared.
     *
     * @param  array<string, mixed>  $overrides  Attributes to override on the copied view (e.g. `label`, `position`).
     * @param  array<string, mixed>  $state_overrides  Saved filter/sort/display state to keep instead of the source's ("Save as new view").
     */
    public function duplicateAsFilterView(BoardView $source, WorkspaceNavigationItem $target_item, array $overrides = [], ?int $created_by_id = null, array $state_overrides = []): BoardView
    {
        $state = array_merge($this->savedState($source), $state_overrides);

        return $target_item->views()->create(array_merge([
            'label' => $source->label,
            'view_type' => $source->view_type,
            'source_view_id' => $source->content_view_id,
            'emoji' => $source->emoji,
            'description' => $source->description,
            'position' => $this->nextViewPosition($target_item),
            'is_primary' => false,
            'pinned' => false,
            'is_locked' => false,
            'locked_by_id' => null,
            'calendar_config' => $source->calendar_config,
            'gantt_config' => $source->gantt_config,
            'created_by_id' => $created_by_id,
        ], $state, $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>  $state_overrides
     * @return array{view: BoardView, column_id_map: array<int, int>, group_id_map: array<int, int>}
     */
    private function copyViewWithContent(BoardView $source, WorkspaceNavigationItem $target_item, array $overrides = [], ?int $created_by_id = null, array $state_overrides = []): array
    {
        $source->loadMissing(['columns', 'groups.items.values']);

        return DB::transaction(function () use ($source, $target_item, $overrides, $created_by_id, $state_overrides) {
            $column_id_map = [];
            $group_id_map = [];
            $column_copies = [];

            $view_copy = $target_item->views()->create(array_merge([
                'label' => $source->label,
                'view_type' => $source->view_type,
                'emoji' => $source->emoji,
                'position' => $this->nextViewPosition($target_item),
                'is_primary' => false,
                'pinned' => false,
                'is_locked' => false,
                'locked_by_id' => null,
                'row_height' => $source->row_height,
                'header_height' => $source->header_height ?? 'single',
                'doc_content' => $source->doc_content,
                // The builder settings are copied, the public token is not:
                // the copy gets its own link the first time it is shared.
                'form_config' => $source->form_config,
                'calendar_config' => $source->calendar_config,
                'gantt_config' => $source->gantt_config,
                'created_by_id' => $created_by_id,
            ], $overrides));

            $this->copyDashboardWidgets($source, $view_copy, $target_item, $created_by_id);

            foreach ($source->columns as $column) {
                $column_copy = $view_copy->columns()->create([
                    'board_id' => $target_item->id,
                    // Subitem columns stay subitem columns, so the copy's hidden subitem columns still apply to subitems.
                    'scope' => $column->scope,
                    'key' => $column->key,
                    'label' => $column->label,
                    'type' => $column->type,
                    'position' => $column->position,
                    'width' => $column->width,
                    'config' => $column->config,
                    // Column permissions travel with the copy, otherwise
                    // duplicating a tab would expose restricted values.
                    'edit_restriction' => $column->edit_restriction,
                    'view_restriction' => $column->view_restriction,
                    'hideable' => $column->hideable,
                    'pinnable' => $column->pinnable,
                ]);
                $column_id_map[$column->id] = $column_copy->id;
                $column_copies[] = $column_copy;
            }

            $this->remapColumnConfigReferences($column_copies, $column_id_map);

            foreach ($source->groups as $group) {
                $group_copy = $view_copy->groups()->create([
                    'board_id' => $target_item->id,
                    'name' => $group->name,
                    'accent_color' => $group->accent_color,
                    'position' => $group->position,
                ]);
                $group_id_map[$group->id] = $group_copy->id;

                foreach ($group->items as $source_item) {
                    $item_copy = $target_item->items()->create([
                        'group_id' => $group_copy->id,
                        'name' => $source_item->name,
                        'position' => $source_item->position,
                        'created_by_id' => $source_item->created_by_id,
                    ]);

                    foreach ($source_item->values as $source_value) {
                        $target_column_id = $column_id_map[$source_value->column_id] ?? null;
                        if ($target_column_id === null) {
                            continue;
                        }

                        $item_copy->values()->create([
                            'column_id' => $target_column_id,
                            'value' => $source_value->value,
                        ]);
                    }
                }
            }

            // An unsaved copy of the source holding the requested state, so the
            // source row itself is never modified.
            $state_source = $source->replicate();
            $state_source->forceFill($state_overrides);
            if (array_key_exists('row_height', $state_overrides)) {
                $view_copy->row_height = $state_overrides['row_height'];
            }
            if (array_key_exists('header_height', $state_overrides)) {
                $view_copy->header_height = $state_overrides['header_height'];
            }

            $view_copy->fill($this->remapColumnReferences($state_source, $column_id_map, $group_id_map))->save();

            return ['view' => $view_copy, 'column_id_map' => $column_id_map, 'group_id_map' => $group_id_map];
        });
    }

    /**
     * A Dashboard tab's widgets and saved filter travel with its copy. Widgets name columns by
     * type and title, so they keep working on another board; the per board filter names
     * column ids and is only kept when the copy stays on the same board.
     */
    private function copyDashboardWidgets(BoardView $source, BoardView $view_copy, WorkspaceNavigationItem $target_item, ?int $created_by_id): void
    {
        if (! in_array($source->view_type, [BoardViewType::Dashboard->value, BoardViewType::Chart->value], true)) {
            return;
        }
        // A Chart tab never opened since widgets came keeps its chart_config, the copy seeds from it.
        if ($source->view_type === BoardViewType::Chart->value && empty(($source->dashboard_config ?? [])['widgets_seeded'])) {
            return;
        }

        $config = $source->dashboard_config ?? [];
        if ($target_item->id !== $source->board_id) {
            unset($config['board_filters']);
        }
        $view_copy->update(['dashboard_config' => [...$config, 'widgets_seeded' => true]]);

        foreach ($source->dashboardWidgets()->get() as $widget) {
            $settings = $widget->settings ?? [];
            unset($settings['board_ids']);

            $view_copy->dashboardWidgets()->create([
                'kind' => $widget->kind,
                'title' => $widget->title,
                'layout' => $widget->layout,
                'settings' => $settings,
                'created_by_id' => $created_by_id,
            ]);
        }
    }

    /**
     * The saved filter/sort/display state of a tab, as view attributes.
     *
     * @return array<string, mixed>
     */
    private function savedState(BoardView $view): array
    {
        return [
            'filter_state' => $view->filter_state,
            'sort_state' => $view->sort_state,
            'group_by_option_id' => $view->group_by_option_id,
            'hidden_column_ids' => $view->hidden_column_ids,
            'pinned_column_ids' => $view->pinned_column_ids,
            'row_height' => $view->row_height,
            'header_height' => $view->header_height ?? 'single',
            'conditional_color_rules' => $view->conditional_color_rules,
        ];
    }

    /**
     * Duplicates every view (tab) of `$source_board` into `$target_board`,
     * preserving each tab's label, position and primary/pinned status — used
     * for a whole-board duplicate, as opposed to {@see duplicateView()}'s
     * single-tab "Duplicate this view". A Doc's body ({@see BoardDoc}) is
     * copied along with them.
     */
    public function duplicateAllViews(WorkspaceNavigationItem $source_board, WorkspaceNavigationItem $target_board, ?int $created_by_id = null): void
    {
        $source_doc = $source_board->doc;
        if ($source_doc) {
            $target_board->doc()->updateOrCreate([], [
                'content' => $source_doc->content,
                'updated_by_id' => $created_by_id,
            ]);
        }

        $views = $source_board->views()->orderBy('position')->get();

        // Tabs that own content first, so filter views can be linked to the copies.
        /** @var array<int, array{view: BoardView, column_id_map: array<int, int>, group_id_map: array<int, int>}> $copies */
        $copies = [];
        foreach ($views->reject(fn (BoardView $view) => $view->isFilterView()) as $view) {
            $copies[$view->id] = $this->copyViewWithContent($view, $target_board, [
                'position' => $view->position,
                'is_primary' => $view->is_primary,
                'pinned' => $view->pinned,
            ], $created_by_id);
        }

        foreach ($views->filter(fn (BoardView $view) => $view->isFilterView()) as $view) {
            $content_copy = $copies[$view->source_view_id] ?? null;
            if ($content_copy === null) {
                continue;
            }

            $this->duplicateAsFilterView($view, $target_board, [
                'source_view_id' => $content_copy['view']->id,
                'position' => $view->position,
                'pinned' => $view->pinned,
                ...$this->remapColumnReferences($view, $content_copy['column_id_map'], $content_copy['group_id_map']),
            ], $created_by_id);
        }
    }

    /**
     * Some columns name other columns of their tab by id, so their copies would still point at
     * the source tab's columns. Repoints each one at the freshly cloned column: a formula's
     * expression and legacy `source_column_ids`, a Date column's `deadline.status_column_id` and
     * `deadline.people_column_id`, and a Progress tracking column's `progress_columns`.
     *
     * @param  array<int, BoardColumn>  $column_copies
     * @param  array<int, int>  $column_id_map  source column id => copy column id
     */
    private function remapColumnConfigReferences(array $column_copies, array $column_id_map): void
    {
        foreach ($column_copies as $column_copy) {
            $config = $column_copy->config;

            if (! is_array($config)) {
                continue;
            }

            // A Date column's Deadline mode and a Progress tracking column name Status columns of the same tab.
            if (is_array($config['deadline'] ?? null) && isset($config['deadline']['status_column_id'])) {
                $config['deadline']['status_column_id'] = $column_id_map[(int) $config['deadline']['status_column_id']] ?? null;
            }

            if (is_array($config['deadline'] ?? null) && isset($config['deadline']['people_column_id'])) {
                $config['deadline']['people_column_id'] = $column_id_map[(int) $config['deadline']['people_column_id']] ?? null;
            }

            if (is_array($config['progress_columns'] ?? null)) {
                $config['progress_columns'] = array_values(array_filter(array_map(
                    fn ($entry) => is_array($entry) && isset($column_id_map[(int) ($entry['column_id'] ?? 0)])
                        ? [...$entry, 'column_id' => $column_id_map[(int) $entry['column_id']]]
                        : null,
                    $config['progress_columns'],
                )));
            }

            if ($column_copy->type !== BoardColumn::TYPE_FORMULA) {
                if ($config !== $column_copy->config) {
                    $column_copy->config = $config;
                    $column_copy->save();
                }

                continue;
            }

            if (isset($config['expression']) && is_string($config['expression'])) {
                $config['expression'] = FormulaReferences::remap($config['expression'], $column_id_map);
            }

            if (isset($config['source_column_ids']) && is_array($config['source_column_ids'])) {
                $config['source_column_ids'] = array_map(fn ($id) => $column_id_map[$id] ?? $id, $config['source_column_ids']);
            }

            $column_copy->config = $config;
            $column_copy->save();
        }
    }

    private function nextViewPosition(WorkspaceNavigationItem $item): int
    {
        return (int) $item->views()->max('position') + 1;
    }

    /**
     * Rebuilds every saved-state field that references a column id so a
     * duplicated tab's saved filters/sort/columns/grouping point at its own
     * freshly cloned columns instead of the source tab's.
     *
     * Rules and Quick filters picks on the virtual Group field hold group ids
     * as values, which are remapped onto the copied groups the same way.
     *
     * @param  array<int, int>  $column_id_map  source column id => copy column id
     * @param  array<int, int>  $group_id_map  source group id => copy group id
     * @return array<string, mixed>
     */
    private function remapColumnReferences(BoardView $source, array $column_id_map, array $group_id_map = []): array
    {
        $filter_state = $source->filter_state;
        if ($filter_state) {
            $filter_state['search_column_ids'] = $this->remapIdList($filter_state['search_column_ids'] ?? [], $column_id_map);

            $filter_state['advanced_filter_rows'] = $this->remapFilterRules($filter_state['advanced_filter_rows'] ?? [], $column_id_map, $group_id_map);

            if (isset($filter_state['advanced_filter_groups']) && is_array($filter_state['advanced_filter_groups'])) {
                $filter_state['advanced_filter_groups'] = collect($filter_state['advanced_filter_groups'])
                    ->filter(fn ($group) => is_array($group))
                    ->map(fn (array $group) => [
                        ...$group,
                        'rules' => $this->remapFilterRules($group['rules'] ?? [], $column_id_map, $group_id_map),
                    ])
                    ->values()
                    ->all();
            }

            // Quick filters picks and exclusions share one shape: facet (column) id => option ids.
            foreach (['quick_filter_selections', 'quick_filter_exclusions'] as $key) {
                if ($key === 'quick_filter_exclusions' && ! isset($filter_state[$key])) {
                    continue;
                }
                $filter_state[$key] = collect($filter_state[$key] ?? [])
                    ->mapWithKeys(fn ($option_ids, $facet_id) => [
                        $this->remapId((string) $facet_id, $column_id_map) => (string) $facet_id === BoardItemFilterEvaluator::GROUP_FIELD_ID
                            ? $this->remapGroupIds((array) $option_ids, $group_id_map)
                            : $option_ids,
                    ])
                    ->all();
            }

            if (isset($filter_state['person_column_ids']) && is_array($filter_state['person_column_ids'])) {
                $filter_state['person_column_ids'] = $this->remapIdList($filter_state['person_column_ids'], $column_id_map);
            }

            if (isset($filter_state['quick_filter_column_ids']) && is_array($filter_state['quick_filter_column_ids'])) {
                $filter_state['quick_filter_column_ids'] = $this->remapIdList($filter_state['quick_filter_column_ids'], $column_id_map);
            }
        }

        $sort_state = $source->sort_state === null ? null : collect($source->sort_state)
            ->map(fn (array $rule) => [
                ...$rule,
                'sort_option_id' => $this->remapId($rule['sort_option_id'] ?? null, $column_id_map),
            ])
            ->all();

        $conditional_color_rules = $source->conditional_color_rules === null ? null : collect($source->conditional_color_rules)
            ->map(fn (array $rule) => [
                ...$rule,
                'column_id' => $this->remapId($rule['column_id'] ?? null, $column_id_map),
            ])
            ->all();

        return [
            'filter_state' => $filter_state,
            'sort_state' => $sort_state,
            'hidden_column_ids' => $source->hidden_column_ids === null ? null : $this->remapIdList($source->hidden_column_ids, $column_id_map),
            'pinned_column_ids' => $source->pinned_column_ids === null ? null : $this->remapIdList($source->pinned_column_ids, $column_id_map),
            'conditional_color_rules' => $conditional_color_rules,
            'group_by_option_id' => $this->remapId($source->group_by_option_id, $column_id_map),
        ];
    }

    /**
     * @param  array<int, mixed>  $rules
     * @param  array<int, int>  $column_id_map
     * @param  array<int, int>  $group_id_map
     * @return array<int, array<string, mixed>>
     */
    private function remapFilterRules(array $rules, array $column_id_map, array $group_id_map): array
    {
        return collect($rules)
            ->filter(fn ($rule) => is_array($rule))
            ->map(function (array $rule) use ($column_id_map, $group_id_map) {
                $remapped = [
                    ...$rule,
                    'column_id' => $this->remapId($rule['column_id'] ?? null, $column_id_map),
                ];
                if (($rule['column_id'] ?? null) === BoardItemFilterEvaluator::GROUP_FIELD_ID && isset($rule['values']) && is_array($rule['values'])) {
                    $remapped['values'] = $this->remapGroupIds($rule['values'], $group_id_map);
                }

                return $remapped;
            })
            ->values()
            ->all();
    }

    /**
     * @param  array<int, mixed>  $group_ids
     * @param  array<int, int>  $group_id_map
     * @return array<int, string>
     */
    private function remapGroupIds(array $group_ids, array $group_id_map): array
    {
        return array_map(
            fn ($id) => isset($group_id_map[(int) $id]) && ctype_digit((string) $id) ? (string) $group_id_map[(int) $id] : (string) $id,
            array_values($group_ids),
        );
    }

    /**
     * @param  array<int, int>  $column_id_map
     * @return array<int, string|null>
     */
    private function remapIdList(array $ids, array $column_id_map): array
    {
        return array_map(fn ($id) => $this->remapId($id, $column_id_map), $ids);
    }

    /**
     * Remaps a single column-id reference. A Group-by id may carry a bucket
     * suffix (`"12:month"`), which is kept. Non-numeric values (e.g. the
     * `"name"` sort sentinel or the `"default"` group-by sentinel) are left
     * untouched, as is any id with no corresponding entry in the map.
     *
     * @param  array<int, int>  $column_id_map
     */
    private function remapId(?string $id, array $column_id_map): ?string
    {
        if ($id === null || preg_match('/^(\d+)(:[a-z_]+)?$/', $id, $matches) !== 1) {
            return $id;
        }

        $column_id = (int) $matches[1];
        $suffix = $matches[2] ?? '';

        return isset($column_id_map[$column_id]) ? $column_id_map[$column_id].$suffix : $id;
    }
}
