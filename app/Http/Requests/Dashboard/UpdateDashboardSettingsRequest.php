<?php

namespace App\Http\Requests\Dashboard;

use App\Services\Dashboard\DashboardBoardService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDashboardSettingsRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'search_query' => ['nullable', 'string', 'max:255'],
            'person_ids' => ['nullable', 'array', 'max:'.DashboardBoardService::MAX_FILTER_PEOPLE],
            'person_ids.*' => ['string', 'max:64'],
            // Quick and advanced filters per connected board, keyed by board id.
            'board_filters' => ['nullable', 'array', 'max:'.DashboardBoardService::MAX_CONNECTED_BOARDS],
            'board_filters.*' => ['array'],
            'board_filters.*.quick_filter_selections' => ['nullable', 'array', 'max:60'],
            'board_filters.*.quick_filter_selections.*' => ['array', 'max:200'],
            'board_filters.*.quick_filter_selections.*.*' => ['string', 'max:64'],
            'board_filters.*.advanced_filter_rows' => ['nullable', 'array', 'max:'.DashboardBoardService::MAX_FILTER_RULES],
            'board_filters.*.advanced_filter_rows.*.id' => ['nullable', 'string', 'max:64'],
            'board_filters.*.advanced_filter_rows.*.column_id' => ['nullable', 'string', 'max:64'],
            'board_filters.*.advanced_filter_rows.*.condition' => ['nullable', 'string', 'max:32'],
            'board_filters.*.advanced_filter_rows.*.value' => ['nullable', 'string', 'max:255'],
            'board_filters.*.advanced_filter_rows.*.values' => ['nullable', 'array', 'max:200'],
            'board_filters.*.advanced_filter_rows.*.values.*' => ['string', 'max:64'],
            'board_filters.*.advanced_filter_rows.*.is_disabled' => ['nullable', 'boolean'],
            'board_filters.*.advanced_filter_operator' => ['nullable', 'in:and,or'],
        ];
    }
}
