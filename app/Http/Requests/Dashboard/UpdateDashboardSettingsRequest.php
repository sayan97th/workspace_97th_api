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
        ];
    }
}
