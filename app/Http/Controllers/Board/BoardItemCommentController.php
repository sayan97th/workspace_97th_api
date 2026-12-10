<?php

namespace App\Http\Controllers\Board;

use App\Events\ItemCommentPosted;
use App\Http\Controllers\Controller;
use App\Http\Requests\Board\ReplaceCommentAttachmentRequest;
use App\Http\Requests\Board\StoreBoardItemCommentRequest;
use App\Http\Requests\Board\ToggleBoardItemCommentReactionRequest;
use App\Http\Requests\Board\UpdateBoardItemCommentRequest;
use App\Http\Resources\BoardItemCommentResource;
use App\Http\Resources\CommentRevisionResource;
use App\Models\BoardItem;
use App\Models\BoardItemComment;
use App\Models\BoardItemCommentAttachment;
use App\Models\Notification;
use App\Models\User;
use App\Models\WorkspaceNavigationItem;
use App\Services\Board\BoardAutomationService;
use App\Services\Board\BoardItemCommentCounter;
use App\Services\Board\CommentAttachmentService;
use App\Services\Board\CommentThreadActionsService;
use App\Services\Board\ScheduledCommentService;
use App\Services\Feed\FeedService;
use App\Services\Feed\FeedUnreadCounter;
use App\Services\Notification\NotificationService;
use App\Support\BoardEditGate;
use App\Support\BoardMembers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class BoardItemCommentController extends Controller
{
    public function __construct(
        private readonly NotificationService $notification_service,
        private readonly FeedService $feed_service,
        private readonly CommentThreadActionsService $comment_actions,
        private readonly BoardAutomationService $automation_service,
        private readonly ScheduledCommentService $scheduled_comments,
        private readonly CommentAttachmentService $comment_attachments,
        private readonly FeedUnreadCounter $unread_counter,
        private readonly BoardItemCommentCounter $comment_counter,
    ) {}

    /**
     * GET /api/boards/{item}/items/{board_item}/comments
     *
     * Top-level comments (updates) for the item, newest first, each with its
     * replies (oldest first) and like/reaction/view/attachment state.
     */
    public function index(WorkspaceNavigationItem $item, BoardItem $board_item): JsonResponse
    {
        $this->ensureItemBelongsToBoard($item, $board_item);

        $comments = $board_item->comments()
            ->whereNull('parent_id')
            ->visibleNow()
            ->with($this->eagerLoads())
            ->pinnedFirst()
            ->get();

        return response()->json([
            'data' => BoardItemCommentResource::collection($comments),
        ]);
    }

    /**
     * POST /api/boards/{item}/items/{board_item}/comments
     *
     * Creates a comment, or (when `parent_id` is given) a reply — including
     * any `@mentions` and file attachments — in a single multipart request.
     */
    public function store(StoreBoardItemCommentRequest $request, WorkspaceNavigationItem $item, BoardItem $board_item): JsonResponse
    {
        $this->ensureItemBelongsToBoard($item, $board_item);
        $validated = $request->validated();

        $scheduled_at = $validated['scheduled_at'] ?? null;

        $comment = $board_item->comments()->create([
            'parent_id' => $validated['parent_id'] ?? null,
            'user_id' => $request->user()?->id,
            'body' => trim($validated['body'] ?? ''),
            'scheduled_at' => $scheduled_at,
        ]);

        // Only people added to the board can be mentioned or notified, see BoardMembers.
        $mentioned_user_ids = BoardMembers::onlyMembers($item, $validated['mentioned_user_ids'] ?? []);
        if ($mentioned_user_ids->isNotEmpty()) {
            $comment->mentions()->createMany(
                $mentioned_user_ids->map(fn ($user_id) => ['user_id' => $user_id])->all()
            );
        }

        $actor = $request->user();
        $notified_user_ids = BoardMembers::onlyMembers($item, $validated['notified_user_ids'] ?? []);

        if ($scheduled_at !== null) {
            // Nothing is sent yet, ScheduledCommentService notifies and broadcasts once it goes live.
            if ($actor) {
                $this->comment_actions->recordNotified($comment, $notified_user_ids, $actor);
            }
        } else {
            if ($actor) {
                $this->notifyCommentCreated($item, $board_item, $comment, $mentioned_user_ids, $actor);

                if ($notified_user_ids->isNotEmpty()) {
                    $this->comment_actions->notifyDirect(
                        comment: $comment,
                        notified_user_ids: $notified_user_ids,
                        actor: $actor,
                        board: $item,
                        link: "/boards/{$item->id}/pulses/{$board_item->id}",
                        action_target: sprintf('on "%s"', $board_item->name),
                        board_item: $board_item,
                    );
                }
            }

            $this->feed_service->autoFollowItem($board_item, $mentioned_user_ids->concat([$actor?->id])->filter());

            $this->automation_service->handleUpdatePosted($board_item, $comment, $request->user());

            broadcast(new ItemCommentPosted($comment))->toOthers();

            $this->feed_service->broadcastUpdate(
                $comment->fresh(['author', 'mentions.user', 'bookmarks', 'views', 'item.board.parent']),
                $item,
                $comment->parent?->author,
            );
        }

        $this->comment_attachments->storeFiles(
            $comment,
            $request->file('attachments', []),
            "board-comment-attachments/{$board_item->id}",
            $request->user(),
        );

        // The row's updates counter on every open view of the board. A scheduled update does not
        // count until it goes live, ScheduledCommentService tells the board then.
        $item_comments = $scheduled_at === null
            ? $this->comment_counter->changed($board_item, BoardItemCommentCounter::ACTION_POSTED, $actor?->id, $comment)
            : $this->comment_counter->summaryFor($board_item);

        return response()->json([
            'message' => 'Comment posted successfully.',
            'comment' => new BoardItemCommentResource($comment->fresh($this->eagerLoads())),
            'item_comments' => $item_comments,
        ], 201);
    }

    /**
     * PATCH /api/boards/{item}/items/{board_item}/comments/{comment}
     *
     * Edits a comment or reply, author-only, same as {@see destroy()}: its
     * body plus, sent as multipart (POST with `_method=PATCH`), the files
     * added (`attachments[]`) and taken off (`removed_attachment_ids[]`).
     */
    public function update(UpdateBoardItemCommentRequest $request, WorkspaceNavigationItem $item, BoardItem $board_item, BoardItemComment $comment): JsonResponse
    {
        $this->ensureItemBelongsToBoard($item, $board_item);
        $this->ensureCommentBelongsToItem($board_item, $comment);
        abort_if($comment->user_id !== $request->user()?->id, 403);

        $validated = $request->validated();
        $this->comment_attachments->editComment(
            comment: $comment,
            body: trim($validated['body'] ?? ''),
            new_files: $request->file('attachments', []),
            removed_attachment_ids: collect($validated['removed_attachment_ids'] ?? []),
            directory: "board-comment-attachments/{$board_item->id}",
            editor: $request->user(),
        );

        // People `@mentioned` while editing are notified like on a new comment, only board members count.
        $new_mention_ids = $this->comment_actions->addEditedMentions(
            comment: $comment,
            mentioned_user_ids: BoardMembers::onlyMembers($item, $validated['mentioned_user_ids'] ?? []),
            actor: $request->user(),
            board: $item,
        );
        if ($new_mention_ids->isNotEmpty()) {
            $this->feed_service->autoFollowItem($board_item, $new_mention_ids);
        }

        return response()->json([
            'message' => 'Comment updated successfully.',
            'comment' => new BoardItemCommentResource($comment->fresh($this->eagerLoads())),
        ]);
    }

    /**
     * DELETE /api/boards/{item}/items/{board_item}/comments/{comment}/attachments/{comment_attachment}
     *
     * Takes one file (a video, an image) off a posted update. Author only,
     * like editing. The stored file is deleted from the disk when it exists.
     */
    public function destroyAttachment(Request $request, WorkspaceNavigationItem $item, BoardItem $board_item, BoardItemComment $comment, BoardItemCommentAttachment $comment_attachment): JsonResponse
    {
        $this->ensureItemBelongsToBoard($item, $board_item);
        $this->ensureCommentBelongsToItem($board_item, $comment);
        abort_if($comment->user_id !== $request->user()?->id, 403);

        $this->comment_attachments->removeAttachment($comment, $comment_attachment);

        return response()->json([
            'message' => 'File removed from the update.',
            'comment' => new BoardItemCommentResource($comment->fresh($this->eagerLoads())),
        ]);
    }

    /**
     * POST /api/boards/{item}/items/{board_item}/comments/{comment}/attachments/{comment_attachment}/replace
     *
     * Swaps one file of a posted update for a new one, e.g. a video recorded
     * again. Author only. The old file is deleted from the disk when it exists.
     */
    public function replaceAttachment(ReplaceCommentAttachmentRequest $request, WorkspaceNavigationItem $item, BoardItem $board_item, BoardItemComment $comment, BoardItemCommentAttachment $comment_attachment): JsonResponse
    {
        $this->ensureItemBelongsToBoard($item, $board_item);
        $this->ensureCommentBelongsToItem($board_item, $comment);
        abort_if($comment->user_id !== $request->user()?->id, 403);

        $this->comment_attachments->replaceAttachment(
            comment: $comment,
            attachment: $comment_attachment,
            file: $request->file('file'),
            directory: "board-comment-attachments/{$board_item->id}",
            uploader: $request->user(),
        );

        return response()->json([
            'message' => 'File replaced.',
            'comment' => new BoardItemCommentResource($comment->fresh($this->eagerLoads())),
        ]);
    }

    /**
     * GET /api/boards/{item}/items/{board_item}/comments/{comment}/revisions
     *
     * The bodies the comment had before each edit, newest edit first, for the
     * "(edited)" marker's history popover.
     */
    public function revisions(WorkspaceNavigationItem $item, BoardItem $board_item, BoardItemComment $comment): JsonResponse
    {
        $this->ensureItemBelongsToBoard($item, $board_item);
        $this->ensureCommentBelongsToItem($board_item, $comment);

        return response()->json([
            'data' => CommentRevisionResource::collection($comment->revisions()->with('editor')->get()),
        ]);
    }

    /**
     * POST /api/boards/{item}/items/{board_item}/comments/{comment}/pin
     *
     * Toggles whether the comment (or reply) is pinned, pinned updates sort
     * ahead of the rest of the thread and the Update Feed. Only people who can
     * edit the board may pin or unpin.
     */
    public function togglePin(Request $request, WorkspaceNavigationItem $item, BoardItem $board_item, BoardItemComment $comment): JsonResponse
    {
        $this->ensureItemBelongsToBoard($item, $board_item);
        $this->ensureCommentBelongsToItem($board_item, $comment);
        BoardEditGate::authorize($item, $request->user());

        $pinned = $this->comment_actions->togglePin($comment);

        return response()->json([
            'message' => $pinned ? 'Comment pinned successfully.' : 'Comment unpinned successfully.',
            'comment' => new BoardItemCommentResource($comment->fresh($this->eagerLoads())),
        ]);
    }

    /**
     * POST /api/boards/{item}/items/{board_item}/comments/{comment}/resolve
     *
     * Toggles whether an update is resolved. Only top-level updates can be, a
     * reply belongs to its thread. Only people who can edit the board may
     * resolve or reopen.
     */
    public function toggleResolve(Request $request, WorkspaceNavigationItem $item, BoardItem $board_item, BoardItemComment $comment): JsonResponse
    {
        $this->ensureItemBelongsToBoard($item, $board_item);
        $this->ensureCommentBelongsToItem($board_item, $comment);
        BoardEditGate::authorize($item, $request->user());
        abort_if($comment->parent_id !== null, 422, 'Only an update can be resolved, not a reply.');

        $resolved = $this->comment_actions->toggleResolved($comment, $request->user());

        return response()->json([
            'message' => $resolved ? 'Thread resolved successfully.' : 'Thread reopened successfully.',
            'comment' => new BoardItemCommentResource($comment->fresh($this->eagerLoads())),
        ]);
    }

    /**
     * DELETE /api/boards/{item}/items/{board_item}/comments/{comment}
     *
     * Author-only — this app has no roles/policy layer on Board controllers.
     * A soft delete: the row and its attachment files stay for
     * {@see CommentThreadActionsService::UNDO_WINDOW_DAYS} days so the drawer's
     * "Undo" can bring it back, `comments:purge-deleted` removes them for good
     * after that.
     */
    public function destroy(Request $request, WorkspaceNavigationItem $item, BoardItem $board_item, BoardItemComment $comment): JsonResponse
    {
        $this->ensureItemBelongsToBoard($item, $board_item);
        $this->ensureCommentBelongsToItem($board_item, $comment);
        abort_if($comment->user_id !== $request->user()?->id, 403);

        $comment->delete();
        $this->unread_counter->broadcastForComment($comment);

        return response()->json([
            'message' => 'Comment deleted successfully.',
            'item_comments' => $this->comment_counter->changed($board_item, BoardItemCommentCounter::ACTION_DELETED, $request->user()?->id, $comment),
        ]);
    }

    /**
     * POST /api/boards/{item}/items/{board_item}/comments/{comment_id}/restore
     *
     * The "Undo" of a delete: brings a soft deleted comment or reply back, with
     * its replies, reactions and attachments. Author-only and only inside the
     * undo window.
     */
    public function restore(Request $request, WorkspaceNavigationItem $item, BoardItem $board_item, int $comment_id): JsonResponse
    {
        $this->ensureItemBelongsToBoard($item, $board_item);

        $comment = BoardItemComment::onlyTrashed()->where('item_id', $board_item->id)->findOrFail($comment_id);
        abort_if($comment->user_id !== $request->user()?->id, 403);
        abort_if($comment->deleted_at->lt(now()->subDays(CommentThreadActionsService::UNDO_WINDOW_DAYS)), 410, 'This comment can no longer be restored.');
        abort_if($comment->parent_id !== null && $comment->parent === null, 409, 'The update this reply belongs to was deleted.');

        $comment->restore();
        $this->unread_counter->broadcastForComment($comment);

        return response()->json([
            'message' => 'Comment restored successfully.',
            'comment' => new BoardItemCommentResource($comment->fresh($this->eagerLoads())),
            'item_comments' => $this->comment_counter->changed($board_item, BoardItemCommentCounter::ACTION_RESTORED, $request->user()?->id, $comment),
        ]);
    }

    /**
     * POST /api/boards/{item}/items/{board_item}/comments/{comment}/like
     *
     * Toggles the current user's like on the comment or reply.
     */
    public function toggleLike(Request $request, WorkspaceNavigationItem $item, BoardItem $board_item, BoardItemComment $comment): JsonResponse
    {
        $this->ensureItemBelongsToBoard($item, $board_item);
        $this->ensureCommentBelongsToItem($board_item, $comment);
        $user_id = $request->user()?->id;

        $like = $comment->likes()->where('user_id', $user_id)->first();
        $like ? $like->delete() : $comment->likes()->create(['user_id' => $user_id]);

        return response()->json([
            'comment' => new BoardItemCommentResource($comment->fresh($this->eagerLoads())),
        ]);
    }

    /**
     * POST /api/boards/{item}/items/{board_item}/comments/{comment}/reactions
     *
     * Toggles the current user's reaction with the given emoji.
     */
    public function toggleReaction(ToggleBoardItemCommentReactionRequest $request, WorkspaceNavigationItem $item, BoardItem $board_item, BoardItemComment $comment): JsonResponse
    {
        $this->ensureItemBelongsToBoard($item, $board_item);
        $this->ensureCommentBelongsToItem($board_item, $comment);
        $user_id = $request->user()?->id;
        $emoji = $request->validated('emoji');

        $reaction = $comment->reactions()->where(['user_id' => $user_id, 'emoji' => $emoji])->first();

        if ($reaction) {
            $reaction->delete();
        } else {
            $comment->reactions()->create(['user_id' => $user_id, 'emoji' => $emoji]);

            if (($actor = $request->user()) && $comment->author) {
                $this->notification_service->notify(
                    recipient: $comment->author,
                    actor: $actor,
                    type: Notification::TYPE_REACTIONS,
                    board: $item,
                    action_label: 'Reacted to your comment',
                    action_target: sprintf('on "%s"', $board_item->name),
                    link: "/boards/{$item->id}/pulses/{$board_item->id}",
                    comment: $comment,
                );
            }
        }

        return response()->json([
            'comment' => new BoardItemCommentResource($comment->fresh($this->eagerLoads())),
        ]);
    }

    /**
     * POST /api/boards/{item}/items/{board_item}/comments/{comment}/seen
     *
     * Toggles the current user's "mark as seen" state on the comment.
     */
    public function toggleSeen(Request $request, WorkspaceNavigationItem $item, BoardItem $board_item, BoardItemComment $comment): JsonResponse
    {
        $this->ensureItemBelongsToBoard($item, $board_item);
        $this->ensureCommentBelongsToItem($board_item, $comment);
        $user_id = $request->user()?->id;

        $view = $comment->views()->where('user_id', $user_id)->first();
        $view ? $view->delete() : $comment->views()->create(['user_id' => $user_id]);
        $this->unread_counter->broadcastTo([$user_id]);

        return response()->json([
            'comment' => new BoardItemCommentResource($comment->fresh($this->eagerLoads())),
        ]);
    }

    /**
     * POST /api/boards/{item}/items/{board_item}/comments/{comment}/mentions-only
     *
     * Toggles the current user's "Notify me only when mentioned" on a
     * top-level update: while on, replies and reactions in its thread no
     * longer notify them, a mention still does.
     */
    public function toggleMentionsOnly(Request $request, WorkspaceNavigationItem $item, BoardItem $board_item, BoardItemComment $comment): JsonResponse
    {
        $this->ensureItemBelongsToBoard($item, $board_item);
        $this->ensureCommentBelongsToItem($board_item, $comment);
        abort_if($comment->parent_id !== null, 422, __('Only an update can be set to notify on mentions only.'));
        $user_id = $request->user()?->id;

        $setting = $comment->mentionsOnlyUsers()->where('user_id', $user_id)->first();
        $setting ? $setting->delete() : $comment->mentionsOnlyUsers()->create(['user_id' => $user_id]);

        return response()->json([
            'comment' => new BoardItemCommentResource($comment->fresh($this->eagerLoads())),
        ]);
    }

    /**
     * POST /api/boards/{item}/items/{board_item}/comments/{comment}/bookmark
     *
     * Toggles the current user's bookmark on the comment or reply, the same
     * bookmark the Update Feed's "Bookmarked" tab lists.
     */
    public function toggleBookmark(Request $request, WorkspaceNavigationItem $item, BoardItem $board_item, BoardItemComment $comment): JsonResponse
    {
        $this->ensureItemBelongsToBoard($item, $board_item);
        $this->ensureCommentBelongsToItem($board_item, $comment);
        $user_id = $request->user()?->id;

        $bookmark = $comment->bookmarks()->where('user_id', $user_id)->first();
        $bookmark ? $bookmark->delete() : $comment->bookmarks()->create(['user_id' => $user_id]);

        return response()->json([
            'comment' => new BoardItemCommentResource($comment->fresh($this->eagerLoads())),
        ]);
    }

    /**
     * GET /api/boards/{item}/items/{board_item}/comments/scheduled
     *
     * The current user's own comments and replies on this item that are still
     * waiting on a future `scheduled_at`, soonest first.
     */
    public function scheduled(Request $request, WorkspaceNavigationItem $item, BoardItem $board_item): JsonResponse
    {
        $this->ensureItemBelongsToBoard($item, $board_item);

        $comments = $board_item->comments()
            ->scheduledBy($request->user()->id)
            ->with($this->eagerLoads(false))
            ->orderBy('scheduled_at')
            ->get();

        return response()->json([
            'data' => BoardItemCommentResource::collection($comments),
        ]);
    }

    /**
     * PATCH /api/boards/{item}/items/{board_item}/comments/{comment}/schedule
     *
     * Moves a scheduled comment to a new time, or sends it right now when
     * `scheduled_at` is null. Author-only, and only while it is still scheduled.
     * Cancelling a schedule is the normal DELETE.
     */
    public function updateSchedule(Request $request, WorkspaceNavigationItem $item, BoardItem $board_item, BoardItemComment $comment): JsonResponse
    {
        $this->ensureItemBelongsToBoard($item, $board_item);
        $this->ensureCommentBelongsToItem($board_item, $comment);
        abort_if($comment->user_id !== $request->user()?->id, 403);
        abort_if($comment->scheduled_at === null || $comment->scheduled_at->isPast(), 422, 'This comment is not scheduled.');

        $validated = $request->validate([
            'scheduled_at' => ['present', 'nullable', 'date', 'after:now'],
        ]);

        if ($validated['scheduled_at'] === null) {
            $this->scheduled_comments->publish($comment);
        } else {
            $comment->update(['scheduled_at' => $validated['scheduled_at']]);
        }

        return response()->json([
            'message' => $validated['scheduled_at'] === null ? 'Comment sent.' : 'Comment rescheduled.',
            'comment' => new BoardItemCommentResource($comment->fresh($this->eagerLoads(false))),
        ]);
    }

    /**
     * Notifies the parent comment's author (on a reply) and every mentioned
     * user (on a mention), skipping self-notifications, via
     * {@see NotificationService}.
     *
     * @param  Collection<int, int>  $mentioned_user_ids
     */
    private function notifyCommentCreated(WorkspaceNavigationItem $item, BoardItem $board_item, BoardItemComment $comment, Collection $mentioned_user_ids, User $actor): void
    {
        $link = "/boards/{$item->id}/pulses/{$board_item->id}";

        if ($comment->parent_id && $comment->parent?->author) {
            $this->notification_service->notify(
                recipient: $comment->parent->author,
                actor: $actor,
                type: Notification::TYPE_REPLIED_THREAD,
                board: $item,
                action_label: 'Replied to your comment',
                action_target: sprintf('on "%s"', $board_item->name),
                link: $link,
                comment: $comment,
            );
        }

        foreach ($mentioned_user_ids as $mentioned_user_id) {
            if ($mentioned_user = User::find($mentioned_user_id)) {
                $this->notification_service->notify(
                    recipient: $mentioned_user,
                    actor: $actor,
                    type: Notification::TYPE_MENTIONED,
                    board: $item,
                    action_label: 'Mentioned you',
                    action_target: sprintf('in a comment on "%s"', $board_item->name),
                    link: $link,
                    comment: $comment,
                );
            }
        }
    }

    /**
     * Relations every {@link BoardItemCommentResource} needs eager-loaded,
     * one level deep into replies unless `$with_replies` is off.
     *
     * @return array<int, string>
     */
    private function eagerLoads(bool $with_replies = true): array
    {
        $own = ['author', 'resolvedBy', 'likes.user', 'reactions.user', 'views.user', 'bookmarks', 'mentionsOnlyUsers', 'mentions', 'notifiedUsers', 'attachments'];

        return $with_replies
            ? [...$own, ...array_map(fn ($relation) => "replies.{$relation}", $own)]
            : $own;
    }

    /**
     * Guard: abort with 404 when the item is not part of the board.
     */
    private function ensureItemBelongsToBoard(WorkspaceNavigationItem $item, BoardItem $board_item): void
    {
        abort_if($board_item->board_id !== $item->id, 404);
    }

    /**
     * Guard: abort with 404 when the comment is not on this item.
     */
    private function ensureCommentBelongsToItem(BoardItem $board_item, BoardItemComment $comment): void
    {
        abort_if($comment->item_id !== $board_item->id, 404);
    }
}
