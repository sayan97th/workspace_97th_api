<?php

namespace App\Http\Requests\Board;

use App\Models\WorkspaceNavigationItem;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Shared validation for the selection action bar's item-ids-only bulk
 * actions: duplicate, archive and delete. The duplicate options are only
 * read by `duplicate`, archive/destroy ignore them:
 * - `with_subitems` defaults true, preserving the original always-deep-copy
 *   behavior of the selection bar's own "Duplicate".
 * - `with_updates` defaults false, copying the updates and replies of every
 *   copied item and subitem (monday's "Duplicate with updates").
 * - `request_key` is a client generated id for one click: a retried request
 *   with the same key returns the copies already made instead of new ones.
 */
class BulkBoardItemsRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $board = $this->route('item');
        $board_id = $board instanceof WorkspaceNavigationItem ? $board->id : null;

        return [
            'item_ids' => ['required', 'array', 'min:1'],
            'item_ids.*' => [
                'integer',
                Rule::exists('board_items', 'id')->where(fn ($query) => $query->where('board_id', $board_id)),
            ],
            'with_subitems' => ['sometimes', 'boolean'],
            'with_updates' => ['sometimes', 'boolean'],
            'request_key' => ['sometimes', 'nullable', 'string', 'max:64'],
        ];
    }
}
