<?php

namespace App\Models;

use App\Services\Notification\NotificationService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One user's "Notify me only when mentioned" on a top-level {@link BoardComment}.
 * {@see NotificationService::notify()} then drops
 * that user's reply and reaction notifications for the thread, keeping
 * mentions and direct "Notify" pings. At most one per user and update
 * (unique `[comment_id, user_id]`), mirroring {@see BoardCommentBookmark}.
 *
 * @property int $id
 * @property int $comment_id
 * @property int $user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read BoardComment $comment
 * @property-read User $user
 */
#[Fillable(['comment_id', 'user_id'])]
class BoardCommentMentionsOnly extends Model
{
    use HasFactory;

    protected $table = 'board_comment_mentions_only';

    /**
     * @return BelongsTo<BoardComment, $this>
     */
    public function comment(): BelongsTo
    {
        return $this->belongsTo(BoardComment::class, 'comment_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
