<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One board connected to a dashboard ("N connected boards" on a monday.com dashboard).
 * Both ends are {@see WorkspaceNavigationItem} leaves: `dashboard_id` has `view_key =
 * dashboard`, `board_id` is a regular board whose Main table the dashboard renders.
 *
 * @property int $id
 * @property int $dashboard_id
 * @property int $board_id
 * @property int $position
 * @property int|null $created_by_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read WorkspaceNavigationItem $dashboard
 * @property-read WorkspaceNavigationItem|null $board
 */
#[Fillable([
    'dashboard_id',
    'board_id',
    'position',
    'created_by_id',
])]
class DashboardBoard extends Model
{
    /**
     * @return BelongsTo<WorkspaceNavigationItem, $this>
     */
    public function dashboard(): BelongsTo
    {
        return $this->belongsTo(WorkspaceNavigationItem::class, 'dashboard_id');
    }

    /**
     * @return BelongsTo<WorkspaceNavigationItem, $this>
     */
    public function board(): BelongsTo
    {
        return $this->belongsTo(WorkspaceNavigationItem::class, 'board_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
        ];
    }
}
