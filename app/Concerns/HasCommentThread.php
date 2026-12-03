<?php

namespace App\Concerns;

use App\Models\BoardAutomation;
use App\Models\BoardComment;
use App\Models\BoardCommentAttachment;
use App\Models\BoardCommentBookmark;
use App\Models\BoardCommentLike;
use App\Models\BoardCommentMention;
use App\Models\BoardCommentMentionsOnly;
use App\Models\BoardCommentNotify;
use App\Models\BoardCommentReaction;
use App\Models\BoardCommentRevision;
use App\Models\BoardCommentView;
use App\Models\BoardItemComment;
use App\Models\BoardItemCommentAttachment;
use App\Models\BoardItemCommentBookmark;
use App\Models\BoardItemCommentLike;
use App\Models\BoardItemCommentMention;
use App\Models\BoardItemCommentMentionsOnly;
use App\Models\BoardItemCommentNotify;
use App\Models\BoardItemCommentReaction;
use App\Models\BoardItemCommentRevision;
use App\Models\BoardItemCommentView;
use App\Models\Notification;
use App\Models\User;
use App\Services\Board\CommentThreadActionsService;
use App\Services\Search\Everything\PlainText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Shared behavior for {@see BoardItemComment} and
 * {@see BoardComment}, the two comment-thread models are
 * otherwise near-identical (item-scoped vs board-scoped), so every relation,
 * cast and scope both need lives here once instead of being hand-copied
 * onto each model.
 *
 * The including model must still define its own `item()`/`board()` parent
 * relation and `*_id` foreign key column, since those are the one thing
 * that genuinely differs between the two.
 */
trait HasCommentThread
{
    /**
     * Keeps the message preview stored on notifications about this comment in
     * step with it: an edit refreshes it, deleting the comment clears it (so
     * removed text never lingers in someone's bell) and restoring brings it back.
     */
    public static function bootHasCommentThread(): void
    {
        // monday's `text_body`: the plain text twin of the formatted body, kept in step on every save.
        static::saving(function (BoardItemComment|BoardComment $comment) {
            if ($comment->isDirty('body') || ($comment->text_body === null && $comment->body !== null)) {
                $text = PlainText::fromMarkdown($comment->body);
                $comment->text_body = $text === '' ? null : $text;
            }
        });

        static::updated(function (BoardItemComment|BoardComment $comment) {
            if ($comment->wasChanged('body')) {
                Notification::forComment($comment)->update(['preview' => Notification::previewFrom($comment->body)]);
            }
        });

        static::deleted(fn (BoardItemComment|BoardComment $comment) => Notification::forComment($comment)->update(['preview' => null]));

        static::restored(fn (BoardItemComment|BoardComment $comment) => Notification::forComment($comment)->update(['preview' => Notification::previewFrom($comment->body)]));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'edited_at' => 'datetime',
            'pinned' => 'boolean',
            'resolved_at' => 'datetime',
        ];
    }

    /**
     * The automation that posted this update, set together with
     * `sender_type = automations` (monday credits such updates to "Automations").
     *
     * @return BelongsTo<BoardAutomation, $this>
     */
    public function automation(): BelongsTo
    {
        return $this->belongsTo(BoardAutomation::class);
    }

    /**
     * Whether an automation posted this update rather than a person.
     */
    public function isFromAutomations(): bool
    {
        return $this->sender_type === Notification::SENDER_AUTOMATIONS;
    }

    /**
     * The top-level comment this is a reply to, if any.
     *
     * @return BelongsTo<static, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(static::class, 'parent_id');
    }

    /**
     * Replies to this comment, oldest first.
     *
     * @return HasMany<static, $this>
     */
    public function replies(): HasMany
    {
        return $this->hasMany(static::class, 'parent_id')->visibleNow()->orderBy('created_at');
    }

    /**
     * The user who wrote this comment.
     *
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    /**
     * The person who marked this thread as resolved, if it is.
     *
     * @return BelongsTo<User, $this>
     */
    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by_id')->withTrashed();
    }

    /**
     * @return HasMany<BoardItemCommentLike|BoardCommentLike, $this>
     */
    public function likes(): HasMany
    {
        return $this->hasMany($this->commentModel('Like'), 'comment_id');
    }

    /**
     * @return HasMany<BoardItemCommentReaction|BoardCommentReaction, $this>
     */
    public function reactions(): HasMany
    {
        return $this->hasMany($this->commentModel('Reaction'), 'comment_id');
    }

    /**
     * @return HasMany<BoardItemCommentView|BoardCommentView, $this>
     */
    public function views(): HasMany
    {
        return $this->hasMany($this->commentModel('View'), 'comment_id');
    }

    /**
     * @return HasMany<BoardItemCommentMention|BoardCommentMention, $this>
     */
    public function mentions(): HasMany
    {
        return $this->hasMany($this->commentModel('Mention'), 'comment_id');
    }

    /**
     * People explicitly notified through the composer's "Notify" action,
     * distinct from {@see mentions()}, see {@see BoardItemCommentNotify}.
     *
     * @return HasMany<BoardItemCommentNotify|BoardCommentNotify, $this>
     */
    public function notifiedUsers(): HasMany
    {
        return $this->hasMany($this->commentModel('Notify'), 'comment_id');
    }

    /**
     * @return HasMany<BoardItemCommentAttachment|BoardCommentAttachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany($this->commentModel('Attachment'), 'comment_id');
    }

    /**
     * @return HasMany<BoardItemCommentBookmark|BoardCommentBookmark, $this>
     */
    public function bookmarks(): HasMany
    {
        return $this->hasMany($this->commentModel('Bookmark'), 'comment_id');
    }

    /**
     * People who asked to hear about this update only when they are mentioned,
     * see {@see BoardItemCommentMentionsOnly}.
     *
     * @return HasMany<BoardItemCommentMentionsOnly|BoardCommentMentionsOnly, $this>
     */
    public function mentionsOnlyUsers(): HasMany
    {
        return $this->hasMany($this->commentModel('MentionsOnly'), 'comment_id');
    }

    /**
     * True when `$user_id` chose "Notify me only when mentioned" on this
     * comment's thread, the setting lives on the top-level update.
     */
    public function isMentionsOnlyFor(int $user_id): bool
    {
        $root_id = $this->parent_id ?? $this->id;

        return $this->commentModel('MentionsOnly')::query()
            ->where('comment_id', $root_id)
            ->where('user_id', $user_id)
            ->exists();
    }

    /**
     * Earlier bodies this comment had before an edit replaced them, newest
     * edit first, see {@see CommentThreadActionsService::editBody()}.
     *
     * @return HasMany<BoardItemCommentRevision|BoardCommentRevision, $this>
     */
    public function revisions(): HasMany
    {
        return $this->hasMany($this->commentModel('Revision'), 'comment_id')->orderByDesc('id');
    }

    /**
     * Resolves e.g. `Like` to `App\Models\BoardItemCommentLike` when included
     * by `BoardItemComment`, or `App\Models\BoardCommentLike` when included
     * by `BoardComment` — keeps every child-table relation above in sync
     * with whichever model the trait is mixed into, without repeating them.
     *
     * @return class-string
     */
    private function commentModel(string $suffix): string
    {
        return static::class.$suffix;
    }

    /**
     * Excludes comments still waiting on a future `scheduled_at` — the
     * normal comment thread and the Update Feed only ever query through this.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeVisibleNow(Builder $query): Builder
    {
        return $query->where(function (Builder $query) {
            $query->whereNull('scheduled_at')->orWhere('scheduled_at', '<=', now());
        });
    }

    /**
     * A user's own not-yet-published scheduled drafts — the Update Feed's
     * "Scheduled" tab.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeScheduledBy(Builder $query, int $user_id): Builder
    {
        return $query->where('user_id', $user_id)->whereNotNull('scheduled_at')->where('scheduled_at', '>', now());
    }

    /**
     * Pinned comments first, then newest first — used wherever a thread or
     * feed wants pinned updates to sort ahead of the rest.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopePinnedFirst(Builder $query): Builder
    {
        return $query->orderByDesc('pinned')->orderByDesc('created_at');
    }
}
