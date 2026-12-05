<?php

namespace App\Http\Requests\Dashboard;

use App\Services\Dashboard\DashboardWidgetService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDashboardWidgetRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'kind' => ['required', 'string', Rule::in(array_keys(DashboardWidgetService::KINDS))],
            'title' => ['nullable', 'string', 'max:120'],
            'settings' => ['nullable', 'array'],
            'layout' => ['nullable', 'array'],
            'layout.x' => ['required_with:layout', 'integer', 'min:0'],
            'layout.y' => ['required_with:layout', 'integer', 'min:0'],
            'layout.w' => ['required_with:layout', 'integer', 'min:1', 'max:'.DashboardWidgetService::GRID_COLUMNS],
            'layout.h' => ['required_with:layout', 'integer', 'min:1'],
        ];
    }
}
