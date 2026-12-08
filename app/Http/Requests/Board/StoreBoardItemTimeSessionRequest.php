<?php

namespace App\Http\Requests\Board;

use App\Http\Controllers\Board\BoardItemTimeSessionController;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreBoardItemTimeSessionRequest extends FormRequest
{
    /**
     * "Add session manually" in the Time Tracking Log. The browser turns the picked date and
     * times into ISO timestamps with its own offset. `user_id` logs the time for someone else,
     * which only board owners may do, see {@see BoardItemTimeSessionController::store()}.
     * `client_request_id` makes a repeated submit return the first session.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'started_at' => ['required', 'date'],
            'ended_at' => ['required', 'date'],
            'user_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'client_request_id' => ['sometimes', 'nullable', 'string', 'max:64'],
        ];
    }
}
