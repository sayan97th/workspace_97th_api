<?php

namespace App\Http\Requests\Dashboard;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * `GET .../widget-data`. `version` is the payload version the client already holds: when
 * nothing changed since, the API answers `{not_modified: true}` instead of the payload.
 */
class ShowDashboardWidgetDataRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'version' => ['nullable', 'string', 'max:64'],
        ];
    }

    /** The version the client holds, null on a first load or a forced refresh. */
    public function knownVersion(): ?string
    {
        $version = $this->validated('version');

        return is_string($version) && $version !== '' ? $version : null;
    }
}
