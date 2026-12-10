<?php

namespace App\Http\Requests\Board;

use Illuminate\Foundation\Http\FormRequest;

/** Renaming an item drawer view from its tab menu. */
class UpdateBoardItemViewRequest extends FormRequest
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
            'label' => ['required', 'string', 'max:80'],
        ];
    }
}
