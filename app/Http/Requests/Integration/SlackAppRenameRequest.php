<?php

namespace App\Http\Requests\Integration;

use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Renaming an existing Slack app takes the same app configuration token as creating one. It must
 * come from a Slack account that is a collaborator of that app.
 */
class SlackAppRenameRequest extends SlackAppCreateRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return array_diff_key(parent::rules(), ['label' => true]);
    }
}
