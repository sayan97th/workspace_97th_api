<?php

namespace App\Http\Requests\Dashboard;

use App\Services\Dashboard\DashboardWidgetService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class SaveDashboardWidgetLayoutRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'layouts' => ['present', 'array', 'max:'.DashboardWidgetService::MAX_WIDGETS],
            'layouts.*.id' => ['required', 'integer', 'distinct'],
            'layouts.*.x' => ['required', 'integer', 'min:0'],
            'layouts.*.y' => ['required', 'integer', 'min:0'],
            'layouts.*.w' => ['required', 'integer', 'min:1', 'max:'.DashboardWidgetService::GRID_COLUMNS],
            'layouts.*.h' => ['required', 'integer', 'min:1'],
        ];
    }
}
