<?php

namespace App\Models;

use App\Services\Notification\NotificationService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One user's "Notify me only when mentioned" on a top-level {@link BoardItemComment}.
 * {@see NotificationService::notify()} then drops
 * that user's reply and reaction notifications for the thread, keeping
 * mentions and direct "Notify" pings. At most one per user and update
 * (unique `[comment_id, user_id]`), mirroring {@see BoardItemCommentBookmark}.
 *
 * @property int $id
 * @property int $comment_id
 * @property int $user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read BoardItemComment $comment
 * @property-read User $user
 */
#[Fillable(['comment_id', 'user_id'])]
class BoardItemCommentMentionsOnly extends Model
{
    use HasFactory;

    protected $table = 'board_item_comment_mentions_only';

    /**
     * @return BelongsTo<BoardItemComment, $this>
     */
    public function comment(): BelongsTo
    {
        return $this->belongsTo(BoardItemComment::class, 'comment_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
