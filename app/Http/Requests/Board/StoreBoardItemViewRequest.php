<?php

namespace App\Http\Requests\Board;

use App\Models\BoardItemView;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** "Add view" in the item drawer: which kind of view, and optionally its tab name. */
class StoreBoardItemViewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'kind' => ['required', 'string', Rule::in(BoardItemView::KINDS)],
            'label' => ['sometimes', 'nullable', 'string', 'max:80'],
        ];
    }
}
