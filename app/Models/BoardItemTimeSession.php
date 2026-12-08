<?php

namespace App\Models;

use App\Services\Board\TimeTrackingSessionService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One session of a Time Tracking cell, a row of its Time Tracking Log. The cell's `seconds` is the
 * sum of its sessions' `duration_seconds`, see {@see TimeTrackingSessionService}.
 *
 * @property int $id
 * @property int $item_id
 * @property int $column_id
 * @property int|null $user_id
 * @property Carbon $started_at
 * @property Carbon $ended_at
 * @property int $duration_seconds
 * @property string $source
 * @property Carbon|null $edited_at
 * @property int|null $edited_by_id
 * @property int|null $created_by_id
 * @property string|null $client_request_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read BoardItem $item
 * @property-read BoardColumn $column
 * @property-read User|null $user
 */
#[Fillable([
    'item_id', 'column_id', 'user_id', 'started_at', 'ended_at', 'duration_seconds', 'source',
    'edited_at', 'edited_by_id', 'created_by_id', 'client_request_id',
])]
class BoardItemTimeSession extends Model
{
    public const SOURCE_TIMER = 'timer';

    public const SOURCE_MANUAL = 'manual';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'edited_at' => 'datetime',
            'duration_seconds' => 'integer',
        ];
    }

    /**
     * Whether the session was typed in or changed by hand, rather than counted by the timer.
     */
    public function isManual(): bool
    {
        return $this->source === self::SOURCE_MANUAL || $this->edited_at !== null;
    }

    /**
     * @return BelongsTo<BoardItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(BoardItem::class, 'item_id');
    }

    /**
     * @return BelongsTo<BoardColumn, $this>
     */
    public function column(): BelongsTo
    {
        return $this->belongsTo(BoardColumn::class, 'column_id');
    }

    /**
     * The person the time belongs to.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
