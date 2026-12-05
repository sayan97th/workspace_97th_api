<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One widget on a dashboard ("Add widget" on a monday.com dashboard): a chart, numbers,
 * battery, calendar, gantt, files gallery, table or a simple card (text, countdown, clock).
 * Data widgets read the dashboard's connected boards, see {@see DashboardBoard}.
 *
 * @property int $id
 * @property int $dashboard_id
 * @property string $kind
 * @property string $title
 * @property array{x: int, y: int, w: int, h: int} $layout
 * @property array<string, mixed>|null $settings
 * @property int|null $created_by_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read WorkspaceNavigationItem $dashboard
 */
#[Fillable([
    'dashboard_id',
    'kind',
    'title',
    'layout',
    'settings',
    'created_by_id',
])]
class DashboardWidget extends Model
{
    /**
     * @return BelongsTo<WorkspaceNavigationItem, $this>
     */
    public function dashboard(): BelongsTo
    {
        return $this->belongsTo(WorkspaceNavigationItem::class, 'dashboard_id');
    }

    /**
     * The payload the dashboard page reads.
     *
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'title' => $this->title,
            'layout' => $this->layout,
            'settings' => (object) ($this->settings ?? []),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'layout' => 'array',
            'settings' => 'array',
        ];
    }
}
