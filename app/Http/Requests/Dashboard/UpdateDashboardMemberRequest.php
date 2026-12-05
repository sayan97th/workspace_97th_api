<?php

namespace App\Http\Requests\Dashboard;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDashboardMemberRequest extends FormRequest
{
    /**
     * The crown next to a person in "Invite team members & guests".
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'is_owner' => ['required', 'boolean'],
        ];
    }
}
