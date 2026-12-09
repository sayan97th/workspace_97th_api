<?php

namespace App\Services\Board;

use App\Http\Controllers\Board\BoardItemCommentController;
use App\Http\Controllers\Board\BoardItemController;
use App\Models\BoardItem;
use App\Models\BoardItemComment;
use App\Models\BoardItemCommentAttachment;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Copies the conversation of a board item onto its duplicate, the row menu's
 * "Duplicate > Updates" option ({@see BoardItemController::bulkDuplicate()}),
 * like monday.com's "Duplicate with updates".
 *
 * Copied for every update and reply:
 * - the record itself, under a new id, keeping its original author, sender
 *   (person or automation), body, `created_at`/`updated_at`, edited, pinned
 *   and resolved state. Checklists (`- [x]` task lists), mentions, links,
 *   formatting and inline images all live inside the Markdown body, so they
 *   come along exactly as they were, completion states included. Inline
 *   images are stored under `inline-images/`, which nothing ever deletes,
 *   so sharing their URLs between both items is safe.
 * - the thread structure: replies are re-pointed at the copied parent
 *   through an original id to copy id map, never at the original.
 * - attachments, as physical copies under the new item's own folder, since
 *   removing an attachment deletes its stored file
 *   ({@see CommentAttachmentService::removeByIds()}).
 * - likes, reactions, mentions, "Notify" picks, "only when mentioned"
 *   choices, seen by and the edit history.
 *
 * Left out on purpose: deleted updates, scheduled updates that are not live
 * yet (they belong to their author's queue and would post twice), personal
 * bookmarks (they would double each person's Saved list) and notifications,
 * so nobody is pinged about a copy.
 */
class BoardItemUpdateDuplicator
{
    /** Same folder {@see BoardItemCommentController} stores update files in, one per item. */
    public const ATTACHMENT_DIRECTORY = 'board-comment-attachments';

    private const INSERT_CHUNK_SIZE = 500;

    /**
     * Relations copied row by row onto each copied update. Bookmarks are
     * personal and stay behind, see the class docs.
     */
    private const COPIED_RELATIONS = ['likes', 'reactions', 'mentions', 'notifiedUsers', 'mentionsOnlyUsers', 'views', 'revisions'];

    /** @var array<int, string> Files stored by the running {@see transaction()}, removed again when it fails. */
    private array $copied_paths = [];

    /**
     * Runs `$callback` in a database transaction. Storage can't roll back
     * with the database, so when anything fails every file copied in the
     * meantime is deleted before the error is rethrown: a failed duplicate
     * never leaves orphaned files or half copied conversations behind.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function transaction(Closure $callback): mixed
    {
        $this->copied_paths = [];

        try {
            return DB::transaction($callback);
        } catch (Throwable $exception) {
            $this->discardCopiedFiles();
            throw $exception;
        } finally {
            $this->copied_paths = [];
        }
    }

    /**
     * Copies every published update of `$original` (and its replies) onto
     * `$copy`. Returns how many updates and replies were copied.
     */
    public function duplicate(BoardItem $original, BoardItem $copy): int
    {
        $comments = BoardItemComment::query()
            ->where('item_id', $original->id)
            ->visibleNow()
            ->with(['attachments', ...self::COPIED_RELATIONS])
            ->orderBy('id')
            ->get();

        if ($comments->isEmpty()) {
            return 0;
        }

        [$roots, $replies] = $comments->partition(fn (BoardItemComment $comment) => $comment->parent_id === null);

        /** @var array<int, int> $copy_ids original update id => its copy's id */
        $copy_ids = [];
        foreach ($roots as $comment) {
            $copy_ids[$comment->id] = $this->copyComment($comment, $copy, null)->id;
        }

        foreach ($replies as $reply) {
            // A reply whose update was deleted is not shown anywhere, so it has nothing to hang under.
            $parent_copy_id = $copy_ids[$reply->parent_id] ?? null;
            if ($parent_copy_id === null) {
                continue;
            }
            $copy_ids[$reply->id] = $this->copyComment($reply, $copy, $parent_copy_id)->id;
        }

        $copied = $comments->filter(fn (BoardItemComment $comment) => isset($copy_ids[$comment->id]));
        foreach (self::COPIED_RELATIONS as $relation) {
            $this->copyRelationRows($copied, $relation, $copy_ids);
        }
        $this->copyAttachments($copied, $copy_ids, $copy->id);

        return count($copy_ids);
    }

    /**
     * One update or reply under a new id. `created_at`/`updated_at` are set
     * by hand so Eloquent keeps them instead of stamping the copy with now.
     */
    private function copyComment(BoardItemComment $comment, BoardItem $copy, ?int $parent_copy_id): BoardItemComment
    {
        $attributes = collect($comment->getAttributes())
            ->except(['id', 'item_id', 'parent_id'])
            ->all();

        $copy_comment = new BoardItemComment;
        $copy_comment->forceFill([...$attributes, 'item_id' => $copy->id, 'parent_id' => $parent_copy_id]);
        $copy_comment->save();

        return $copy_comment;
    }

    /**
     * Copies the rows of one has many relation (likes, reactions...) of every
     * copied update in bulk, pointed at the update's copy. Raw attributes are
     * used so every column, timestamps included, is kept as stored.
     *
     * @param  Collection<int, BoardItemComment>  $comments
     * @param  array<int, int>  $copy_ids
     */
    private function copyRelationRows(Collection $comments, string $relation, array $copy_ids): void
    {
        $rows = [];
        foreach ($comments as $comment) {
            foreach ($comment->getRelation($relation) as $row) {
                $rows[] = $this->rowFor($row, $copy_ids[$comment->id]);
            }
        }

        if ($rows === []) {
            return;
        }

        $model = (new BoardItemComment)->{$relation}()->getRelated();
        foreach (array_chunk($rows, self::INSERT_CHUNK_SIZE) as $chunk) {
            $model->newQuery()->insert($chunk);
        }
    }

    /**
     * Copies the files of every copied update. Each file is copied on the
     * disk (a server side copy on S3) under the new item's folder, so either
     * item can remove its file without breaking the other. A file that is
     * already missing on the disk is skipped and logged, the original was
     * broken too; any other storage failure aborts the whole duplicate.
     *
     * @param  Collection<int, BoardItemComment>  $comments
     * @param  array<int, int>  $copy_ids
     */
    private function copyAttachments(Collection $comments, array $copy_ids, int $copy_item_id): void
    {
        $rows = [];

        foreach ($comments as $comment) {
            foreach ($comment->attachments as $attachment) {
                $file_path = $this->copyStoredFile($attachment, $copy_item_id);
                if ($file_path === null) {
                    continue;
                }
                $rows[] = [...$this->rowFor($attachment, $copy_ids[$comment->id]), 'file_path' => $file_path];
            }
        }

        foreach (array_chunk($rows, self::INSERT_CHUNK_SIZE) as $chunk) {
            BoardItemCommentAttachment::query()->insert($chunk);
        }
    }

    private function copyStoredFile(BoardItemCommentAttachment $attachment, int $copy_item_id): ?string
    {
        $disk = Storage::disk(config('filesystems.app_disk'));

        if (! $disk->exists($attachment->file_path)) {
            Log::warning('Skipped a missing update attachment while duplicating an item.', [
                'attachment_id' => $attachment->id,
                'file_path' => $attachment->file_path,
            ]);

            return null;
        }

        $extension = pathinfo($attachment->file_path, PATHINFO_EXTENSION);
        $new_path = self::ATTACHMENT_DIRECTORY."/{$copy_item_id}/".Str::uuid().($extension !== '' ? ".{$extension}" : '');

        if (! $disk->copy($attachment->file_path, $new_path)) {
            throw new RuntimeException("Could not copy the update attachment {$attachment->id}.");
        }

        $this->copied_paths[] = $new_path;

        return $new_path;
    }

    /**
     * @return array<string, mixed>
     */
    private function rowFor(Model $row, int $comment_copy_id): array
    {
        return [...collect($row->getAttributes())->except('id')->all(), 'comment_id' => $comment_copy_id];
    }

    private function discardCopiedFiles(): void
    {
        if ($this->copied_paths === []) {
            return;
        }

        try {
            Storage::disk(config('filesystems.app_disk'))->delete($this->copied_paths);
        } catch (Throwable $exception) {
            Log::warning('Could not remove files copied by a failed item duplicate.', [
                'file_paths' => $this->copied_paths,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
