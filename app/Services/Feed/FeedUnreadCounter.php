<?php

namespace App\Services\Feed;

use App\Events\FeedUnreadCountChanged;
use App\Models\BoardComment;
use App\Models\BoardItemComment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Throwable;

/**
 * The Update Feed (Inbox) unread count behind the top bar's red bubble, and
 * the live sync that keeps that bubble right without a refresh.
 *
 * An update counts when the viewer has not seen it and it concerns them:
 * they were `@mentioned` in it, or it replies to their own update. Own posts
 * and boards hidden from the inbox never count. Every change to that number
 * (a card closed, "Mark all as read", a seen toggle in the item drawer, a
 * board hidden, an update deleted or restored) calls {@see broadcastTo()} so
 * every open tab and device of that person shows the same count at once.
 */
class FeedUnreadCounter
{
    public function count(User $user): int
    {
        $workspace_ids = $user->workspaces()->pluck('workspaces.id');
        $count = 0;

        foreach ([BoardItemComment::class, BoardComment::class] as $model_class) {
            $count += $this->concernedUnreadQuery($model_class, $user, $workspace_ids)->count();
        }

        return $count;
    }

    /**
     * {@see count()} split by board, keyed by board id, for the inbox's
     * per board unread badges.
     *
     * @return array<int, int>
     */
    public function countByBoard(User $user): array
    {
        $workspace_ids = $user->workspaces()->pluck('workspaces.id');
        $counts = [];

        $item_counts = $this->concernedUnreadQuery(BoardItemComment::class, $user, $workspace_ids)
            ->join('board_items', 'board_item_comments.item_id', '=', 'board_items.id')
            ->selectRaw('board_items.board_id as feed_board_id, count(*) as feed_count')
            ->groupBy('feed_board_id')
            ->pluck('feed_count', 'feed_board_id');

        $board_counts = $this->concernedUnreadQuery(BoardComment::class, $user, $workspace_ids)
            ->selectRaw('board_id as feed_board_id, count(*) as feed_count')
            ->groupBy('feed_board_id')
            ->pluck('feed_count', 'feed_board_id');

        foreach ([$item_counts->all(), $board_counts->all()] as $rows) {
            foreach ($rows as $board_id => $count) {
                $counts[$board_id] = ($counts[$board_id] ?? 0) + (int) $count;
            }
        }

        return $counts;
    }

    /**
     * Pushes the fresh count to each user's `feed.{user_id}` channel. A
     * websocket server that is down never fails the request that changed the
     * count, the inbox then catches up on its next REST refresh.
     *
     * @param  iterable<int, User|int>  $users
     */
    public function broadcastTo(iterable $users): void
    {
        $user_ids = collect($users)
            ->map(fn (User|int $user) => $user instanceof User ? $user->id : (int) $user)
            ->filter()
            ->unique()
            ->values();

        if ($user_ids->isEmpty()) {
            return;
        }

        User::query()->whereIn('id', $user_ids)->get()
            ->each(fn (User $user) => $this->broadcastCount($user->id, $this->count($user)));
    }

    /** Pushes a count the caller already computed, see {@see broadcastTo()}. */
    public function broadcastCount(int $user_id, int $unread_count): void
    {
        try {
            broadcast(new FeedUnreadCountChanged($user_id, $unread_count));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Everyone whose count a comment can move when it is deleted or restored:
     * the people it `@mentions` and the author of the update it replies to.
     * For a top-level update the same goes for each reply under it, whose
     * replies by other people also counted for the update's own author.
     */
    public function broadcastForComment(BoardItemComment|BoardComment $comment): void
    {
        $comment->loadMissing('mentions', 'parent');
        $user_ids = $comment->mentions->pluck('user_id');

        if ($comment->parent !== null) {
            $user_ids->push($comment->parent->user_id);
        }

        if ($comment->parent_id === null) {
            $replies = $comment->replies()->with('mentions')->get();
            $user_ids = $user_ids->merge($replies->flatMap(fn ($reply) => $reply->mentions->pluck('user_id')));
            if ($replies->contains(fn ($reply) => $reply->user_id !== $comment->user_id)) {
                $user_ids->push($comment->user_id);
            }
        }

        $this->broadcastTo($user_ids);
    }

    /**
     * @param  class-string<BoardItemComment>|class-string<BoardComment>  $model_class
     * @param  Collection<int, int>  $workspace_ids
     * @return Builder<BoardItemComment>|Builder<BoardComment>
     */
    private function concernedUnreadQuery(string $model_class, User $user, Collection $workspace_ids): Builder
    {
        $is_item = $model_class === BoardItemComment::class;
        $table = (new $model_class)->getTable();
        // Read fresh on purpose: a board hidden earlier in the same request must already be left out.
        $hidden_board_ids = $user->feedHiddenBoards()->pluck('board_id');

        return $model_class::query()
            ->visibleNow()
            ->where("{$table}.user_id", '!=', $user->id)
            ->where(function (Builder $q) use ($user) {
                $q->whereHas('mentions', fn (Builder $mq) => $mq->where('user_id', $user->id))
                    ->orWhereHas('parent', fn (Builder $pq) => $pq->where('user_id', $user->id));
            })
            ->whereHas($is_item ? 'item.board' : 'board', fn (Builder $q) => $q
                ->whereIn('workspace_id', $workspace_ids)
                ->whereNotIn('id', $hidden_board_ids))
            ->whereDoesntHave('views', fn (Builder $q) => $q->where('user_id', $user->id));
    }
}
