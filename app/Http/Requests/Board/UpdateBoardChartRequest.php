<?php

namespace App\Http\Requests\Board;

use App\Http\Controllers\Board\BoardChartViewController;
use App\Services\Board\BoardChartConfigService;
use App\Services\Dashboard\DashboardBoardService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Saves a Chart tab's settings (the same shape as a dashboard Chart widget's settings) and its
 * filter (text, people and this board's Quick and Advanced filters), see
 * {@see BoardChartViewController::update()}.
 */
class UpdateBoardChartRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $aggregates = BoardChartConfigService::AGGREGATES;

        return [
            'settings' => ['required', 'array'],
            'settings.chart_type' => ['sometimes', 'nullable', 'string', Rule::in(BoardChartConfigService::CHART_TYPES)],
            'settings.x_axis' => ['sometimes', 'nullable', 'string', 'max:255'],
            'settings.split_by' => ['sometimes', 'nullable', 'string', 'max:255'],
            'settings.aggregate' => ['sometimes', 'nullable', 'string', Rule::in($aggregates)],
            'settings.value_column' => ['sometimes', 'nullable', 'string', 'max:255'],
            'settings.date_bucket' => ['sometimes', 'nullable', 'string', Rule::in(['day', 'week', 'month'])],
            'settings.show_labels' => ['sometimes', 'boolean'],
            'settings.show_empty_values' => ['sometimes', 'boolean'],
            'settings.sort_by' => ['sometimes', 'nullable', 'string', Rule::in(['default', 'x_asc', 'x_desc', 'y_asc', 'y_desc'])],
            'settings.y_axis_mode' => ['sometimes', 'nullable', 'string', Rule::in(['all_at_once', 'one_by_one'])],
            'settings.y_columns' => ['sometimes', 'nullable', 'array', 'max:'.BoardChartConfigService::MAX_SERIES],
            'settings.y_columns.*.column' => ['required', 'string', 'max:255'],
            'settings.y_columns.*.aggregate' => ['required', 'string', Rule::in($aggregates)],
            'settings.y_columns.*.label' => ['sometimes', 'nullable', 'string', 'max:40'],
            'settings.y_columns.*.color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'settings.is_cumulative' => ['sometimes', 'boolean'],
            'settings.benchmark_value' => ['sometimes', 'nullable', 'numeric', 'between:-1000000000000,1000000000000'],
            'settings.benchmark_label' => ['sometimes', 'nullable', 'string', 'max:40'],
            'settings.group_ids' => ['sometimes', 'nullable', 'array', 'max:500'],
            'settings.group_ids.*' => ['string', 'max:64'],
            'settings.category_styles' => ['sometimes', 'nullable', 'array', 'max:'.BoardChartConfigService::MAX_CATEGORIES],
            'settings.category_styles.*' => ['array'],
            'settings.category_styles.*.label' => ['sometimes', 'nullable', 'string', 'max:60'],
            'settings.category_styles.*.color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'settings.category_order' => ['sometimes', 'nullable', 'array', 'max:'.BoardChartConfigService::MAX_CATEGORIES],
            'settings.category_order.*' => ['string', 'max:255'],
            'settings.funnel_order' => ['sometimes', 'nullable', 'array', 'max:'.BoardChartConfigService::MAX_CATEGORIES],
            'settings.funnel_order.*' => ['string', 'max:255'],
            'settings.funnel_hidden' => ['sometimes', 'nullable', 'array', 'max:'.BoardChartConfigService::MAX_CATEGORIES],
            'settings.funnel_hidden.*' => ['string', 'max:255'],
            'settings.benchmarks' => ['sometimes', 'nullable', 'array', 'max:'.BoardChartConfigService::MAX_BENCHMARKS],
            'settings.benchmarks.*.value' => ['present', 'nullable', 'numeric', 'between:-1000000000000,1000000000000'],
            'settings.benchmarks.*.label' => ['sometimes', 'nullable', 'string', 'max:40'],
            'settings.benchmarks.*.color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'settings.category_limit' => ['sometimes', 'nullable', 'array'],
            'settings.category_limit.mode' => ['required_with:settings.category_limit', 'string', Rule::in(['top', 'bottom'])],
            'settings.category_limit.count' => ['required_with:settings.category_limit', 'integer', 'between:1,100'],
            'settings.table_columns' => ['sometimes', 'nullable', 'array', 'max:'.BoardChartConfigService::MAX_CATEGORIES],
            'settings.table_columns.*' => ['string', 'max:255'],
            'settings.funnel_color_mode' => ['sometimes', 'nullable', 'string', Rule::in(BoardChartConfigService::FUNNEL_COLOR_MODES)],

            'filter' => ['sometimes', 'array'],
            'filter.search_query' => ['nullable', 'string', 'max:255'],
            'filter.person_ids' => ['nullable', 'array', 'max:'.DashboardBoardService::MAX_FILTER_PEOPLE],
            'filter.person_ids.*' => ['string', 'max:64'],
            'filter.board_filters' => ['nullable', 'array', 'max:'.DashboardBoardService::MAX_CONNECTED_BOARDS],
            'filter.board_filters.*' => ['array'],
            'filter.board_filters.*.quick_filter_selections' => ['nullable', 'array', 'max:60'],
            'filter.board_filters.*.quick_filter_selections.*' => ['array', 'max:200'],
            'filter.board_filters.*.quick_filter_selections.*.*' => ['string', 'max:64'],
            'filter.board_filters.*.advanced_filter_rows' => ['nullable', 'array', 'max:'.DashboardBoardService::MAX_FILTER_RULES],
            'filter.board_filters.*.advanced_filter_rows.*.id' => ['nullable', 'string', 'max:64'],
            'filter.board_filters.*.advanced_filter_rows.*.column_id' => ['nullable', 'string', 'max:64'],
            'filter.board_filters.*.advanced_filter_rows.*.condition' => ['nullable', 'string', 'max:32'],
            'filter.board_filters.*.advanced_filter_rows.*.value' => ['nullable', 'string', 'max:255'],
            'filter.board_filters.*.advanced_filter_rows.*.values' => ['nullable', 'array', 'max:200'],
            'filter.board_filters.*.advanced_filter_rows.*.values.*' => ['string', 'max:64'],
            'filter.board_filters.*.advanced_filter_rows.*.is_disabled' => ['nullable', 'boolean'],
            'filter.board_filters.*.advanced_filter_operator' => ['nullable', 'in:and,or'],
        ];
    }
}
