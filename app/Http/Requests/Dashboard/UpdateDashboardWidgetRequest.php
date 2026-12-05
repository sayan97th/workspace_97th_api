<?php

namespace App\Http\Requests\Dashboard;

use App\Services\Dashboard\DashboardWidgetService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDashboardWidgetRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'settings' => ['sometimes', 'array'],
            'layout' => ['sometimes', 'array'],
            'layout.x' => ['required_with:layout', 'integer', 'min:0'],
            'layout.y' => ['required_with:layout', 'integer', 'min:0'],
            'layout.w' => ['required_with:layout', 'integer', 'min:1', 'max:'.DashboardWidgetService::GRID_COLUMNS],
            'layout.h' => ['required_with:layout', 'integer', 'min:1'],
        ];
    }
}
