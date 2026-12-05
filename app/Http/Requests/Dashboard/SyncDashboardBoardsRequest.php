<?php

namespace App\Http\Requests\Dashboard;

use App\Services\Dashboard\DashboardBoardService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class SyncDashboardBoardsRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'board_ids' => ['present', 'array', 'max:'.DashboardBoardService::MAX_CONNECTED_BOARDS],
            'board_ids.*' => ['integer', 'distinct'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'board_ids.max' => 'A dashboard can connect up to '.DashboardBoardService::MAX_CONNECTED_BOARDS.' boards.',
        ];
    }
}
