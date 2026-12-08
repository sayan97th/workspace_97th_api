<?php

namespace App\Http\Resources;

use App\Models\BoardItemTimeSession;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the Time Tracking Log.
 *
 * @mixin BoardItemTimeSession
 */
class BoardItemTimeSessionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'item_id' => $this->item_id,
            'column_id' => $this->column_id,
            'user_id' => $this->user_id,
            'user' => $this->whenLoaded('user', fn () => $this->user === null ? null : [
                'id' => $this->user->id,
                'full_name' => $this->user->full_name,
                'profile_photo_url' => $this->user->profile_photo_url,
            ]),
            'started_at' => $this->started_at->toIso8601String(),
            'ended_at' => $this->ended_at->toIso8601String(),
            'duration_seconds' => $this->duration_seconds,
            'source' => $this->source,
            'is_manual' => $this->isManual(),
            'edited_at' => $this->edited_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
