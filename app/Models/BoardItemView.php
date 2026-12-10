<?php

namespace App\Models;

use App\Http\Controllers\Board\BoardItemViewController;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A view added to a board's item drawer with "Add view", shown as a tab next
 * to Updates, Activity Log and Files on every item of the board. See
 * {@see BoardItemViewController}.
 *
 * @property int $id
 * @property int $board_id
 * @property string $kind
 * @property string $label
 * @property int $position
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read WorkspaceNavigationItem $board
 * @property-read User|null $creator
 */
#[Fillable(['board_id', 'kind', 'label', 'position', 'created_by'])]
class BoardItemView extends Model
{
    public const KIND_ITEM_CARD = 'item_card';

    public const KIND_ITEM_DESCRIPTION = 'item_description';

    public const KIND_FILE_GALLERY = 'file_gallery';

    public const KIND_INFO_BOXES = 'info_boxes';

    public const KIND_DEPENDENCIES = 'dependencies';

    public const KIND_AUTOMATIONS = 'automations';

    /** Every kind "Add view" offers, each drawn by its own panel in the drawer. */
    public const KINDS = [
        self::KIND_ITEM_CARD,
        self::KIND_ITEM_DESCRIPTION,
        self::KIND_FILE_GALLERY,
        self::KIND_INFO_BOXES,
        self::KIND_DEPENDENCIES,
        self::KIND_AUTOMATIONS,
    ];

    /** Most views one board's item drawer holds, keeps the tab row and the All menu readable. */
    public const MAX_PER_BOARD = 20;

    protected function casts(): array
    {
        return [
            'board_id' => 'integer',
            'position' => 'integer',
            'created_by' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<WorkspaceNavigationItem, $this>
     */
    public function board(): BelongsTo
    {
        return $this->belongsTo(WorkspaceNavigationItem::class, 'board_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'label' => $this->label,
            'position' => $this->position,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
